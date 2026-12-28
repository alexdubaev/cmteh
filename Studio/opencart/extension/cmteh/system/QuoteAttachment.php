<?php
declare(strict_types=1);
namespace Cmteh;

/** Only communicate with the local daemon. Never pass a customer path, argument or URL. */
final class QuoteAttachment
{
    private const SOCKET = 'unix:///run/clamav/clamd.ctl';

    public static function scannerReady(): bool
    {
        $version = self::command("zVERSION\0");
        if (!preg_match('~^ClamAV [^/]+/[1-9][0-9]*/([A-Za-z]{3} [A-Za-z]{3} +[0-9]{1,2} [0-9:]{8} [0-9]{4})$~D', $version, $m)) return false;
        $date = strtotime($m[1]);
        return $date !== false && $date >= time()-72*3600 && $date <= time()+3600;
    }

    /** clean = AV checked, table = strict two-column text, all other outcomes stay in quarantine. */
    public static function inspect(array $file): string
    {
        if (!isset($file['bytes'],$file['filename'],$file['file_hash'])
            || !hash_equals($file['file_hash'],hash('sha256',$file['bytes']))
            || (isset($file['file_size']) && strlen($file['bytes']) !== (int)$file['file_size'])) {
            throw new \RuntimeException('Invalid attachment');
        }
        $bytes = $file['bytes'];
        if (self::scannerReady()) {
            $result = self::command("zINSTREAM\0", $bytes);
            if ($result === 'stream: OK') return 'clean';
            if (str_ends_with($result, ' FOUND')) return 'infected';
        }
        // Never give the file to a spreadsheet parser or mail it as an attachment in degraded mode.
        $ext = strtolower(pathinfo($file['filename'], PATHINFO_EXTENSION));
        if (in_array($ext, ['csv','txt'], true) && strlen($bytes) <= 262144) {
            $rows = preg_split('/\r\n?|\n/', preg_replace('/^\xEF\xBB\xBF/', '', $bytes), 1002);
            if (count($rows) > 1001) return 'unavailable';
            $items = 0;
            foreach ($rows as $i => $line) {
                if ($line === '') continue;
                if (!$i && preg_match('/^(Артикул|SKU)[,;\t](Количество|Qty)$/iuD', $line)) continue;
                if (!preg_match('~^[A-Za-zА-Яа-яЁё0-9][A-Za-zА-Яа-яЁё0-9_ /-]{0,62}[,;\t][1-9][0-9]{0,6}$~uD', $line)) return 'unavailable';
                ++$items;
            }
            if ($items) return 'table';
        }
        return 'unavailable';
    }

    private static function command(string $command, ?string $bytes = null): string
    {
        if (!function_exists('stream_socket_client')) return '';
        $socket = @stream_socket_client(self::SOCKET, $errno, $error, 1);
        if (!$socket) return '';
        try {
            $until = hrtime(true) + 5000000000;
            if (!stream_set_timeout($socket, 1) || @fwrite($socket, $command) !== strlen($command)) return '';
            if ($bytes !== null) {
                for ($i=0; $i<strlen($bytes); $i+=65536) {
                    $chunk = substr($bytes,$i,65536);
                    $packet = pack('N',strlen($chunk)).$chunk;
                    if (hrtime(true)>$until || @fwrite($socket,$packet)!==strlen($packet)) return '';
                }
                if (@fwrite($socket,pack('N',0))!==4) return '';
            }
            $reply = '';
            while (strlen($reply)<512 && hrtime(true)<$until) {
                $part = @fread($socket,512);
                if ($part===false || $part==='') return '';
                $reply .= $part;
                if (str_ends_with($reply,"\0")) return substr($reply,0,-1);
            }
            return '';
        } finally {
            fclose($socket);
        }
    }
}
