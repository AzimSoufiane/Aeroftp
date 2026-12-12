<?php
declare(strict_types=1);

namespace AeroFTP\Drivers;

use AeroFTP\Models\Site;

final class DriverFactory
{
    public static function forSite(array $site): ProtocolDriver
    {
        $password = Site::password($site);
        return $site['protocol'] === 'sftp'
            ? new SftpDriver($site, $password)
            : new FtpsDriver($site, $password);
    }
}
