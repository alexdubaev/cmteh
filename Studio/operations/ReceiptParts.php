<?php
declare(strict_types=1);
namespace Cmteh;

final class ReceiptParts
{
    // Do not echo arbitrary comments, links or unrelated spreadsheet columns to an unverified address.
    public static function read(array $data): array
    {
        $parts = [];
        $partial = false;
        $add = static function($sku,$qty=null,$title='') use (&$parts,&$partial) {
            $sku = trim((string)$sku);
            if (strlen($sku)>128 || !preg_match('~^(?=.*[0-9])[\pL0-9][\pL0-9+_/ -]{0,62}$~uD',$sku) || count($parts)>=300) {
                $partial = true;
                return;
            }
            $parts[] = [$sku,preg_match('/^[1-9]\d{0,6}$/D',(string)$qty) ? (string)$qty : '',$title];
        };
        foreach ($data['items']??[] as $item) $add($item['article'],$item['quantity'],$item['product_title']??'');
        if (!$parts && preg_match('/^Артикул: ([^\r\n]+)/u',$data['message']??'',$m)) $add($m[1]);
        if (!isset($data['input_kind'])) return [$parts,$partial];
        $text = $data['list_text']??'';
        $xlsx = false;
        if ($data['input_kind']==='file') {
            $file = $data['attachment']??null;
            if (!$file || !hash_equals($data['file_hash'],hash('sha256',$file['bytes']))) return [[],true];
            $ext = strtolower(pathinfo($file['filename'],PATHINFO_EXTENSION));
            if (!in_array($ext,['txt','csv','xlsx'],true)) return [[],true];
            $xlsx = $ext==='xlsx';
            if (!$xlsx) {
                $text = $file['bytes'];
                if (!mb_check_encoding($text,'UTF-8')) $text = mb_convert_encoding($text,'UTF-8','Windows-1251');
            }
        }
        try {
            $rows = $xlsx ? self::sheet($file['bytes']) : self::lines($text);
            $sku = 0;
            $qty = 1;
            $mapped = false;
            foreach ($rows as $row) {
                if (count($parts)>=300) { $partial=true; break; }
                if (!$row || str_starts_with($row[0]??'','Из файла ')) continue;
                if (count($row)>128) { $partial=true; continue; }
                foreach ($row as $i=>$cell) {
                    if (preg_match('/^(артикул|номер детали|sku|part number|oem)$/iu',trim($cell))) {
                        $mapped=true;
                        $sku=$i;
                        $qty=-1;
                        foreach ($row as $j=>$heading) if (preg_match('/^(количество|кол[-. ]?во|qty|quantity|шт\.?)$/iu',trim($heading))) $qty=$j;
                        continue 2;
                    }
                }
                if (!$mapped && (count($row)>2 || !isset($row[0]))) { $partial=true; continue; }
                $add($row[$sku]??'',trim($row[$qty]??''));
            }
        } catch (\Throwable) {return [[],true];}
        return [$parts,$partial || !$parts];
    }

    private static function lines(string $text): \Generator
    {
        $text = ltrim($text,"\xEF\xBB\xBF");
        if (strlen($text)>1000000) throw new \LengthException();
        foreach (preg_split('/\r\n?|\n/',$text,1002) as $line) {
            if (trim($line)==='') continue;
            if (strlen($line)>4096) throw new \LengthException();
            $delimiter = str_contains($line,"\t") ? "\t" : (str_contains($line,';')?';':',');
            $row = str_getcsv($line,$delimiter,'"','');
            if (count($row)===1 && preg_match('/^(\S+)\s+[xх×]?\s*(\d+)$/u',trim($line),$m)) $row=[$m[1],$m[2]];
            yield $row;
        }
    }

    private static function sheet(string $bytes): \Generator
    {
        $tmp=tmpfile();
        if (!$tmp || fwrite($tmp,$bytes)!==strlen($bytes)) throw new \RuntimeException();
        $zip=new \ZipArchive();
        if ($zip->open(stream_get_meta_data($tmp)['uri'],\ZipArchive::RDONLY)!==true) throw new \RuntimeException();
        try {
            $xml=static function(string $name) use ($zip) {
                $raw=$zip->getFromName($name,1500001);
                if (!$raw || strlen($raw)>1500000 || str_contains($raw,"\0") || stripos($raw,'<!DOCTYPE')!==false
                    || substr_count($raw,'<')>60000) throw new \RuntimeException();
                $dom=new \DOMDocument();
                if (!@$dom->loadXML($raw,LIBXML_NONET) || $dom->doctype) throw new \RuntimeException();
                return $dom;
            };
            $strings=[];
            if ($zip->locateName('xl/sharedStrings.xml')!==false) {
                foreach ($xml('xl/sharedStrings.xml')->getElementsByTagName('si') as $si) $strings[]=$si->textContent;
            }
            $sheet=$xml('xl/worksheets/sheet1.xml');
            foreach ($sheet->getElementsByTagName('row') as $row) {
                $cells=[];
                foreach ($row->getElementsByTagName('c') as $cell) {
                    if (!preg_match('/^([A-Z]+)\d+$/D',$cell->getAttribute('r'),$m)) continue;
                    if (count($cells)>128) throw new \LengthException();
                    $v=$cell->getElementsByTagName('v')->item(0)?->textContent??'';
                    $cells[match($m[1]) { 'A'=>0, 'B'=>1, default=>$m[1] }] = match($cell->getAttribute('t')) {
                        's'=>$strings[(int)$v]??'', 'inlineStr'=>$cell->textContent, default=>$v
                    };
                }
                if ($cells) yield $cells;
            }
            if ($zip->locateName('xl/worksheets/sheet2.xml')!==false) yield [''];
        } finally { $zip->close(); fclose($tmp); }
    }
}
