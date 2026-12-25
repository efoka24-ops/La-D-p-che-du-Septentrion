<?php

declare(strict_types=1);

namespace App\Import;

use App\Newsroom\Media\MediaLibrary;

/** Téléchargement par cURL : http ou https seulement, 10 Mo au plus, délai court (hébergement mutualisé). */
final class CurlImageFetcher implements ImageFetcher
{
    public function __construct(private int $timeout = 20)
    {
    }

    public function fetch(string $url): ?string
    {
        if (!preg_match('#^https?://#i', $url) || !function_exists('curl_init')) {
            return null;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'dds-reprise');
        $out = fopen($tmp, 'w');
        $ch = curl_init($url);
        $received = 0;
        curl_setopt_array($ch, [
            CURLOPT_FILE => $out,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => 'LaDepecheReprise/1.0',
            CURLOPT_NOPROGRESS => false,
            CURLOPT_PROGRESSFUNCTION => function ($ch, $total, $now) use (&$received) {
                $received = $now;

                return $now > MediaLibrary::MAX_BYTES ? 1 : 0; // interrompt un fichier trop lourd
            },
        ]);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($out);
        if ($ok !== true || $status !== 200 || $received > MediaLibrary::MAX_BYTES || filesize($tmp) === 0) {
            @unlink($tmp);

            return null;
        }

        return $tmp;
    }
}
