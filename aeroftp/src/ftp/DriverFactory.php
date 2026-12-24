<?php
declare(strict_types=1);

namespace AeroFTP;

final class DriverFactory
{
    public static function forSite(array $site): ProtocolDriver
    {
        if ($m = manques()) {
            throw new InputException('Client FTP indisponible, il manque : ' . implode(', ', $m) . '.', 503);
        }
        $password = Site::password($site);
        return $site['protocol'] === 'sftp'
            ? new SFTPDriver($site, $password)
            : new FTPSDriver($site, $password);
    }
}
