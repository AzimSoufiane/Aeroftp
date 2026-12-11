import asyncio
import time

import pytest

from aeroftp.backoff import Backoff
from aeroftp.cache import ListingCache
from aeroftp.checkpoint import Checkpoint, CheckpointStore, checkpoint_key
from aeroftp.models import Direction, Protocol, RemoteEntry, SiteProfile, TransferTask
from aeroftp.ratelimit import TokenBucket
from aeroftp.telemetry import RateMeter, format_bytes, format_eta
from aeroftp.transport import RingBuffer, clamp_block_size, hash_prefix


class FakeClock:
    def __init__(self):
        self.t = 0.0

    def __call__(self):
        return self.t


def test_ema_formula():
    clock = FakeClock()
    m = RateMeter(alpha=0.25, interval=0.5, clock=clock)
    clock.t = 0.5
    assert m.add(500)  # 1000 o/s, premier échantillon
    assert m.rate == pytest.approx(1000)
    clock.t = 1.0
    assert m.add(1000)  # instantané 2000 o/s
    assert m.rate == pytest.approx(0.25 * 2000 + 0.75 * 1000)
    clock.t = 1.2
    assert not m.add(10)  # < 500 ms : pas de nouvel échantillon
    assert m.eta(1250) == pytest.approx(1.0)
    assert m.eta(0) == 0.0


def test_formatting():
    assert format_bytes(512) == "512 o"
    assert format_bytes(1536) == "1.5 Kio"
    assert format_eta(None) == "—"
    assert format_eta(75) == "1:15"
    assert format_eta(3725) == "1:02:05"


def test_backoff_grows_and_caps():
    b = Backoff(base=1, factor=2, maximum=5, jitter=0)
    assert [b.delay(i) for i in range(1, 6)] == [1, 2, 4, 5, 5]


def test_listing_cache_ttl():
    clock = FakeClock()
    c = ListingCache(ttl=10, clock=clock)
    e = [RemoteEntry("a", "/x/a", False)]
    c.put("/x/", e)
    assert c.get("/x") == e
    clock.t = 11
    assert c.get("/x") is None
    c.put("/x", e)
    c.invalidate("/x")
    assert c.get("/x") is None


async def test_token_bucket_limits_rate():
    bucket = TokenBucket(rate=200_000, burst=20_000)
    start = time.monotonic()
    for _ in range(10):
        await bucket.acquire(20_000)
    elapsed = time.monotonic() - start
    assert elapsed >= 0.8  # 200 ko à 200 ko/s, moins la rafale initiale


async def test_token_bucket_unlimited_is_instant():
    bucket = TokenBucket(None)
    await asyncio.wait_for(bucket.acquire(10**9), 0.1)


def test_profile_from_url_and_roundtrip():
    p = SiteProfile.from_url("sftp://bob:p%40ss@example.org:2222/srv/data")
    assert p.protocol == Protocol.SFTP
    assert (p.host, p.port, p.username, p.password) == ("example.org", 2222, "bob", "p@ss")
    assert p.remote_dir == "/srv/data"
    assert SiteProfile.from_url("ftps://h:990").protocol == Protocol.FTPS_IMPLICIT
    assert SiteProfile.from_url("ftps://h").effective_port == 21
    data = p.to_dict()
    assert "password" not in data
    q = SiteProfile.from_dict(data)
    assert q.password is None and q.port == 2222 and q.id == p.id
    with pytest.raises(ValueError):
        SiteProfile.from_url("http://example.org")


def test_permissions_str():
    assert RemoteEntry("a", "/a", False, permissions=0o754).permissions_str == "-rwxr-xr--"


def test_task_progress():
    t = TransferTask(Direction.DOWNLOAD, "/l", "/r", size=200, transferred=50)
    assert t.progress == 0.25


def test_checkpoint_store_persists(tmp_path):
    path = tmp_path / "cp.json"
    store = CheckpointStore(path)
    key = checkpoint_key("site", "download", "/r", "/l")
    store.save(Checkpoint(key, "site", "download", "/l", "/r", 1234, 5000, 100.0))
    reloaded = CheckpointStore(path)
    cp = reloaded.get(key)
    assert cp is not None and cp.offset == 1234
    assert cp.matches_source(5000, 101.0)
    assert not cp.matches_source(5001, 100.0)
    assert not cp.matches_source(5000, 200.0)
    reloaded.remove(key)
    assert CheckpointStore(path).get(key) is None


def test_checkpoint_store_ignores_corrupt_file(tmp_path):
    path = tmp_path / "cp.json"
    path.write_text("{ pas du json")
    assert CheckpointStore(path).all() == []


async def test_ring_buffer_order_and_bound():
    ring = RingBuffer(slots=2, block_size=4)
    received = []

    async def consumer():
        while (item := await ring.get()) is not None:
            slot, view = item
            received.append(bytes(view))
            ring.release(slot)

    task = asyncio.create_task(consumer())
    await ring.put(b"abcdefghij")  # découpé en blocs de 4
    ring.close()
    await task
    assert received == [b"abcd", b"efgh", b"ij"]


def test_block_size_clamped():
    assert clamp_block_size(1) == 64 * 1024
    assert clamp_block_size(10**9) == 256 * 1024


def test_hash_prefix(tmp_path):
    import hashlib

    f = tmp_path / "f"
    f.write_bytes(b"0123456789")
    assert hash_prefix(str(f), 4).hexdigest() == hashlib.sha256(b"0123").hexdigest()
