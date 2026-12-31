<?php
declare(strict_types=1);

namespace Cmteh\MaxBot;

use RuntimeException;

final class Documents
{
    // Only the signed MAX update supplies these URLs. Never forward bot credentials to media hosts.
    public static function host(string $url): string
    {
        $parts=parse_url($url);
        $host=strtolower($parts['host']??'');
        if (($parts['scheme']??'')!=='https'||($parts['port']??443)!==443||
            isset($parts['user'])||isset($parts['pass'])||preg_match('~[\x00-\x20\\\\]~',$url)||
            !preg_match('~^(?:[a-z0-9-]+\.)+(?:oneme\.ru|max\.ru|okcdn\.ru|mycdn\.me|userapi\.com|vkuseraudio\.net)$~D',$host)) {
            throw new RuntimeException('media host');
        }
        return $host;
    }

    public static function download(string $url): string
    {
        for ($hop=0;$hop<4;$hop++) {
            $host=self::host($url);
            $ip=gethostbynamel($host)[0]??'';
            if (!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4|FILTER_FLAG_GLOBAL_RANGE)) throw new RuntimeException('address');
            $bytes='';
            $c=curl_init($url);
            curl_setopt_array($c,[
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
                CURLOPT_RESOLVE=>["$host:443:$ip"],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>50,
                CURLOPT_MAXFILESIZE=>104857600,CURLOPT_WRITEFUNCTION=>static function($c,string $chunk) use (&$bytes): int {
                    if (strlen($bytes)+strlen($chunk)>104857600) return 0;
                    $bytes.=$chunk;
                    return strlen($chunk);
                }
            ]);
            if (!curl_exec($c)) throw new RuntimeException('download');
            $status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);
            if ($status===200 && $bytes!=='') return $bytes;
            if ($status<300||$status>=400) break;
            $url=(string)curl_getinfo($c,CURLINFO_REDIRECT_URL);
        }
        throw new RuntimeException('media response');
    }

    public static function read(string $bytes,string $ext,\Closure $provider): string
    {
        if (str_starts_with($bytes,"PK\x03\x04")) {
            $tmp=tmpfile();
            if (!$tmp||fwrite($tmp,$bytes)!==strlen($bytes)) throw new RuntimeException('buffer');
            $zip=new \ZipArchive();
            if ($zip->open(stream_get_meta_data($tmp)['uri'],\ZipArchive::RDONLY)!==true) throw new RuntimeException('archive');
            try {
                if ($zip->locateName('xl/workbook.xml')!==false) return self::workbook($zip);
                if ($zip->locateName('content.xml')!==false) {
                    $budget=33554432;
                    $doc=self::xml($zip,'content.xml',$budget);
                    $out=[];
                    foreach ($doc->getElementsByTagNameNS('*','p') as $p) $out[]=$p->textContent;
                    return implode("\n",$out);
                }
            } finally { $zip->close(); fclose($tmp); }
        } elseif (str_starts_with($bytes,"\xd0\xcf\x11\xe0")&&$ext!=='doc'&&$ext!=='ppt') {
            return $provider('xls',$bytes);
        } elseif (!str_starts_with($bytes,'%PDF-')) {
            if (str_starts_with($bytes,"\xff\xfe")||str_starts_with($bytes,"\xfe\xff")) {
                $bytes=mb_convert_encoding(substr($bytes,2),'UTF-8',$bytes[0]==="\xff"?'UTF-16LE':'UTF-16BE');
            }
            if (!preg_match('~[\x00-\x08\x0e-\x1f]~',$bytes)) {
                $text=mb_check_encoding($bytes,'UTF-8')?$bytes:mb_convert_encoding($bytes,'UTF-8','Windows-1251');
                if (preg_match('~<(?:html|table|Workbook)\b~i',$text)) {
                    $text=html_entity_decode(strip_tags(preg_replace(['~</(?:tr|row)>~i','~</(?:td|cell)>~i'],["\n","\t"],$text)) ,ENT_QUOTES|ENT_HTML5,'UTF-8');
                }
                return trim(str_replace(["\xef\xbb\xbf","\r\n","\r"],['',"\n","\n"],$text));
            }
        }
        return $provider('ocr',$bytes);
    }

    private static function xml(\ZipArchive $zip,string $name,int &$budget): \DOMDocument
    {
        $meta=$zip->statName($name);
        if (!$meta||($budget-=$meta['size'])<0) throw new RuntimeException('expanded workbook');
        $xml=$zip->getFromName($name,$meta['size']+1);
        $doc=new \DOMDocument();
        if (!$xml||str_contains($xml,"\0")||stripos($xml,'<!DOCTYPE')!==false||
            !@$doc->loadXML($xml,LIBXML_NONET|LIBXML_COMPACT)||$doc->doctype) throw new RuntimeException('xml');
        return $doc;
    }

    private static function workbook(\ZipArchive $zip): string
    {
        $budget=33554432;
        $strings=[]; $out='';
        if ($zip->locateName('xl/sharedStrings.xml')!==false) {
            $doc=self::xml($zip,'xl/sharedStrings.xml',$budget);
            foreach ($doc->getElementsByTagName('si') as $si) $strings[]=$si->textContent;
            unset($si,$doc);
        }
        for ($i=0;$i<$zip->numFiles;$i++) {
            $name=$zip->getNameIndex($i);
            if (!preg_match('~^xl/worksheets/[^/]+\.xml$~D',$name)) continue;
            $sheet=self::xml($zip,$name,$budget);
            $out.="\n\n";
            foreach ($sheet->getElementsByTagName('row') as $row) {
                $values=[]; $size=strlen($out);
                foreach ($row->getElementsByTagName('c') as $cell) {
                    $type=$cell->getAttribute('t');
                    $raw=$cell->getElementsByTagName($type==='inlineStr'?'is':'v')->item(0)?->textContent??'';
                    if ($type==='s') $raw=$strings[(int)$raw]??'';
                    if ($raw==='') continue;
                    $column=preg_replace('~[^A-Z]~','',$cell->getAttribute('r'));
                    $values[]=$column.': '.trim($raw);
                    if (($size+=strlen($raw)+strlen($column)+3)>16777216) throw new RuntimeException('sheet size');
                }
                if ($values) $out.=implode("\t",$values)."\n";
            }
            unset($cell,$row,$sheet);
        }
        return trim($out);
    }
}
