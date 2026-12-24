<?php
/** File des transferts : états, réservation, reprise après la mort d'un worker. Aucun serveur. */
declare(strict_types=1);

require __DIR__ . '/lib.php';
$d = dossier_temp();
putenv("AEROFTP_DATA=$d/data");
putenv("HOME=$d");
putenv("USERPROFILE=$d");
require dirname(__DIR__) . '/aeroftp/src/ftp/bootstrap.php';

use AeroFTP\Backoff;
use AeroFTP\DriverException;
use AeroFTP\InputException;
use AeroFTP\Job;
use AeroFTP\SiteBlock;
use AeroFTP\Telemetry;
use AeroFTP\Transfer;
use AeroFTP\WorkerLock;

$creer = fn(int $n) => Transfer::create(array_map(fn($i) => ['direction' => 'get', 'source' => "/s$i", 'dest' => "/d$i", 'size' => 10], range(1, $n)),
    ['site_id' => str_repeat('a', 16), 'racine' => $d, 'policy' => 'newer']);
$vide = function () {
    foreach (['attente', 'encours', 'finis'] as $s) {
        array_map('unlink', glob(AeroFTP\dossier_ftp("transferts/$s") . '/*.json'));
    }
};
$etat = fn(string $id) => Transfer::find($id)['state'];

echo "Débit et attente\n";
test('attente exponentielle plafonnée, gigue de 20 %', function () {
    $b = new Backoff(2.0, 300.0, 0.0);
    egal([2.0, 4.0, 8.0, 256.0, 300.0, 300.0], array_map($b->delay(...), [1, 2, 3, 8, 9, 50]));
    $j = array_map((new Backoff())->delay(...), array_fill(0, 200, 3));
    egal(true, min($j) >= 6.4 && max($j) <= 9.6 && min($j) < max($j));
});
test('débit lissé et temps restant', function () {
    $t = 0.0;
    $m = new Telemetry(clock: function () use (&$t) { return $t; });
    $t = 0.4;
    egal(false, $m->add(500));
    $t = 1.0;
    egal(true, $m->add(500));
    egal([1000.0, 5], [$m->rate, $m->eta(5000)]);
    $t = 2.0;
    $m->add(5000);
    egal(2000.0, $m->rate);
    for ($i = 0; $i < 60; $i++) {
        $t += 1;
        $m->add(0);
    }
    egal(null, $m->eta(5000), 'transfert bloqué : pas de temps restant inventé');
});

echo "États\n";
test('ordre d\'arrivée, un transfert par worker', function () use ($creer, $vide) {
    $ids = $creer(450);
    egal(450, count(array_unique($ids)));
    $verrous = array_map(WorkerLock::acquire(...), ['wa', 'wb', 'wc']);
    egal([$ids[0], $ids[1], $ids[2]], [Transfer::claim('wa')['id'], Transfer::claim('wb')['id'], Transfer::claim('wc')['id']]);
    egal(['attente' => 447, 'encours' => 3, 'finis' => 0], Transfer::overview()['counts']);
    array_map(fn($v) => $v->release(), $verrous);
    $vide();
});
test('worker mort : son transfert est repris, avec son point de reprise', function () use ($creer, $vide) {
    [$id] = $creer(1);
    $mort = WorkerLock::acquire('wmort');
    $w = WorkerLock::acquire('wvif');
    Transfer::claim('wmort');
    Transfer::progress($id, 'wmort', ['offset' => 7]);
    egal(null, Transfer::claim('wvif'), 'tant qu\'il vit, personne n\'y touche');
    $mort->release();
    $t = Transfer::claim('wvif');
    egal([$id, 7, 1, 'running'], [$t['id'], $t['offset'], $t['attempts'], $t['state']]);
    egal(false, Transfer::progress($id, 'wmort', ['offset' => 9]), 'l\'ancien worker n\'écrit plus');
    $w->release();
    for ($i = 0; $i < 10 && Transfer::find($id)['state'] !== 'failed'; $i++) {
        $x = WorkerLock::acquire("wx$i");
        Transfer::claim("wx$i");
        $x->release();
    }
    egal('failed', Transfer::find($id)['state'], 'un fichier qui tue chaque worker finit par être abandonné');
    $vide();
});
test('nouvelle tentative : pas avant l\'heure', function () use ($creer, $vide, $etat) {
    [$id] = $creer(1);
    $w = WorkerLock::acquire('w1');
    Transfer::claim('w1');
    Transfer::retryLater($id, 'w1', 0.3, 1, 'coupure', 'network');
    egal(['retrying', null], [$etat($id), Transfer::claim('w1')]);
    usleep(350_000);
    egal($id, Transfer::claim('w1')['id']);
    $w->release();
    $vide();
});
test('annulation, relance, retrait de la liste', function () use ($creer, $vide, $etat) {
    [$a, $b, $c] = $creer(3);
    $w = WorkerLock::acquire('w1');
    egal([true, 'cancelled', false], [Transfer::cancel($a), $etat($a), Transfer::cancel($a)]);
    egal([true, 'queued'], [Transfer::retry($a), $etat($a)]);
    egal(false, Transfer::retry($a), 'seuls les échoués et annulés se relancent');
    // Annulé pendant le transfert : le worker l'apprend, puis nettoie.
    Transfer::claim('w1');
    Transfer::cancel($a);
    egal(false, Transfer::progress($a, 'w1', ['done' => 5]));
    egal([true, 'cancelled'], [Transfer::find($a)['cleanup'], $etat($a)]);
    // Relancé avant que le worker ait rendu la main : personne d'autre ne le prend.
    Transfer::retry($a);
    $w2 = WorkerLock::acquire('w2');
    egal($b, Transfer::claim('w2')['id']);
    Transfer::release($a, 'w1');
    $w3 = WorkerLock::acquire('w3');
    egal([$c, $a], [Transfer::claim('w3')['id'], Transfer::claim('w1')['id']]);
    // Terminé malgré une annulation arrivée trop tard : le fichier est là, on le dit.
    Transfer::cancel($a);
    Transfer::finish($a, 'w1', 'done');
    egal(['done', false], [$etat($a), Transfer::retry($a)]);
    egal([true, null], [Transfer::forget($a), Transfer::find($a)]);
    egal(false, Transfer::forget($c), 'un transfert en cours ne se retire pas');
    // Échec avec fichier partiel : retiré seulement après nettoyage.
    Transfer::progress($b, 'w2', ['decided' => true]);
    Transfer::finish($b, 'w2', 'failed', 'x', 'remote');
    Transfer::forget($b);
    Transfer::finish($c, 'w3', 'done');
    $w3->release();
    egal([$b, true], [($t = Transfer::claim('w2'))['id'], $t['cleanup']]);
    Transfer::release($b, 'w2', true);
    egal(null, Transfer::find($b));
    $w->release();
    $w2->release();
    $vide();
});
test('réservation concurrente : 400 transferts, 6 processus, aucun doublon', function () use ($d, $creer, $vide) {
    $ids = $creer(400);
    $code = 'require $argv[1]; $n = "w" . $argv[2]; $l = AeroFTP\WorkerLock::acquire($n);
        while ($t = AeroFTP\Transfer::claim($n)) { echo $t["id"], "\n"; AeroFTP\Transfer::finish($t["id"], $n, "done"); }';
    $procs = [];
    foreach (range(1, 6) as $i) {
        $procs[] = [proc_open([PHP_BINARY, '-r', $code, '--', dirname(__DIR__) . '/aeroftp/src/ftp/bootstrap.php', (string) $i], [1 => ['file', "$d/pris$i", 'w']], $p)];
    }
    foreach ($procs as [$p]) {
        egal(0, proc_close($p));
    }
    $pris = array_merge(...array_map(fn($i) => file("$d/pris$i", FILE_IGNORE_NEW_LINES), range(1, 6)));
    egal([400, []], [count($pris), array_diff($ids, $pris)]);
    egal(['attente' => 0, 'encours' => 0, 'finis' => 400], Transfer::overview()['counts']);
    $vide();
});
test('20 000 transferts : la file reste rapide', function () use ($creer, $vide) {
    $creer(20000);
    $w = WorkerLock::acquire('w1');
    $t = microtime(true);
    for ($i = 0; $i < 300; $i++) {
        Transfer::finish(Transfer::claim('w1')['id'], 'w1', 'done');
    }
    $ms = (microtime(true) - $t) / 300 * 1000;
    $t = microtime(true);
    Transfer::overview();
    $vue = (microtime(true) - $t) * 1000;
    echo sprintf("      %.1f ms par transfert, vue d'ensemble en %.0f ms\n", $ms, $vue);
    egal(true, $ms < 50 && $vue < 1000);
    $w->release();
    $vide();
});

echo "Blocage d'un site et demandes\n";
test('erreur définitive : le site est mis à l\'arrêt jusqu\'à sa modification', function () {
    $s = ['id' => str_repeat('b', 16), 'secret' => 'x'];
    SiteBlock::set($s, new DriverException('coupure', DriverException::NETWORK));
    egal(null, SiteBlock::get($s));
    SiteBlock::set($s, new DriverException('refusé', DriverException::AUTH));
    egal(['refusé', 'auth'], [SiteBlock::get($s)->getMessage(), SiteBlock::get($s)->kind()]);
    egal(null, SiteBlock::get(['secret' => 'nouveau'] + $s));
    SiteBlock::clear($s['id']);
    egal(null, SiteBlock::get($s));
});
test('demande interrompue : signalée, jamais rejouée', function () {
    leve(fn() => Job::create('formater', []), InputException::class);
    $id = Job::create('delete', ['site' => 'x', 'paths' => ['/a']]);
    $w = WorkerLock::acquire('wj');
    egal($id, Job::claim('wj')['id']);
    egal(null, Job::claim('wj'));
    $w->release();
    egal(null, Job::claim('wautre'));
    egal('failed', Job::find($id)['state']);
    egal(null, Job::find('../../secret'));
});
bilan();
