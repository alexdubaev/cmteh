<?php
declare(strict_types=1);

namespace Cmteh\MaxBot;

trait ScanDialogue
{
    private function offerScan(array $sources): array
    {
        $state=&$this->s;
        if (($state['mode']??'')==='offer') $sources=array_merge($state['sources'],$sources);
        unset($state['job'],$state['scan'],$state['key'],$state['leadContact'],$state['policy']);
        $state['mode']='offer';
        $state['sources']=$sources;
        $count=count($sources);
        $intro=$count>1?"Получено материалов — $count. Обработаю вместе.":'Проверю номера по каталогу. Если на фото нет номера, попробую определить вид детали.';
        return $this->view($intro."\n\nПо кнопке «Распознать с ИИ» передам фото, документ или текст списка в DeepSeek. Проверьте все листы и уберите личные данные. Менеджеру пока ничего не отправлю.",
            ['scan'=>'Распознать с ИИ'],['discard'=>'Отменить']);
    }

    private function scanButton(string $action): array
    {
        $s=&$this->s;
        switch ($action) {
            case 'scan':
                $s['mode']='scanning';
                $s['job']=bin2hex(random_bytes(16));
                return $this->view('Читаю список и сверяю артикулы с каталогом. Пришлю результат сюда.',['discard'=>'Отменить']);
            case 'fix':
                $s['mode']='fix';
                return $this->view("Напишите номер строки, артикул и количество. Например, «2 SU64596 3». Чтобы убрать строку, напишите «Удалить 2».",['preview'=>'К списку']);
            case 'discard':
                unset($s['job'],$s['sources'],$s['scan']);
                if (!empty($s['items'])) return $this->review([]);
                return $this->button('menu');
            case 'accept':
                $items=$s['items']??[];
                if (count($items)>=50) return $this->review([]);
                $added=[];
                while (isset($s['scan']['rows'][count($added)])) {
                    $pair=$s['scan']['rows'][count($added)];
                    $s['items'][]=$pair;
                    if (count($s['items'])>50||mb_strlen($this->summary())>2100) break;
                    $added[]=$pair;
                }
                $s['items']=$items;
                $s['scan']['rows']=array_slice($s['scan']['rows'],count($added));
                $s['scan']['page']=0;
                if (!$s['scan']['rows']) unset($s['scan']);
                return $this->review($added);
            case 'next':
                $s['scan']['page']++;
                break;
            case 'prev':
                $s['scan']['page']--;
                break;
        }
        return $this->preview($s,$s['scan']);
    }

    private function editScan(string $text): array
    {
        $scan=&$this->s['scan'];
        if (preg_match('~^удалить\s+(\d+)$~iuD',$text,$m)&&isset($scan['rows'][$m[1]-1])) {
            array_splice($scan['rows'],$m[1]-1,1);
            if (!$scan['rows']) return $this->scanButton('discard');
        } elseif (preg_match('~^(\d+)\s+([\p{L}\d._/-]{1,128})\s+([1-9]\d{0,4}|100000)$~uD',$text,$m)&&isset($scan['rows'][$m[1]-1])) {
            $matches=$this->matches($m[2],true);
            $scan['rows'][$m[1]-1]=[count($matches)===1?$matches[0]:['sku'=>$m[2],'manual'=>true,'price'=>null],(int)$m[3]];
        } else return $this->scanButton('fix');
        $scan['page']=intdiv($m[1]-1,10);
        return $this->preview($this->s,$scan);
    }

    public function preview(array &$state,array $result): array
    {
        $this->s=&$state;
        unset($state['sources'],$state['job']);
        $state['mode']='preview';
        $count=count($result['rows']);
        $warning=implode("\n",array_slice($result['warnings'],0,5));
        if (!$count&&!empty($result['names'])) {
            $choices=[];
            foreach ($result['names'] as $name) {
                foreach ($this->matches($name) as $row) $choices[$row['sku']]=$row;
            }
            $title='На фото, возможно, '.implode(', ',array_slice($result['names'],0,4)).'. Точный номер и совместимость по виду подтвердить нельзя.';
            if ($choices) {
                unset($state['scan']);
                $state['choices']=array_slice(array_values($choices),0,5);
                $state['mode']='search';
                $buttons=[];
                foreach ($state['choices'] as $i=>$row) {
                    $title.="\n".($i+1).'. '.mb_substr($row['title'],0,95);
                    $buttons[]=['pick-'.$i=>($i+1).'. '.$row['sku']];
                }
                $buttons[]=['model'=>'Уточнить по модели'];
                $buttons[]=['discard'=>'Назад'];
                return $this->view(trim($warning."\n".$title),...$buttons);
            }
            $warning=trim($warning."\n".$title);
        }
        if ($count&&!empty($result['names'])) $warning.="\nБез номера, уточнить по модели — ".implode(', ',array_slice($result['names'],0,4));
        if (!$count) {
            unset($state['scan']);
            return $this->view($warning."\nПришлите фото маркировки покрупнее, другой файл или вставьте текст. Если номера нет, опишите деталь и модель техники.",['model'=>'Подбор по модели'],['discard'=>'Назад']);
        }
        $last=intdiv($count-1,10);
        $page=min($last,max(0,$result['page']??0));
        $result['page']=$page;
        $state['scan']=$result;
        $found=count(array_filter($result['rows'],fn($pair)=>empty($pair[0]['manual'])));
        $text="Распознано позиций — $count. В каталоге — $found.\nПроверьте номера и количество.";
        if ($warning) $text.="\n".$warning;
        foreach (array_slice($result['rows'],$page*10,10,true) as $i=>[$row,$n]) {
            $label=!empty($row['manual'])?'уточнит менеджер':self::money($row['price']===null?null:$row['price']*$n);
            $text.="\n\n".($i+1).'. '.$row['sku'].' × '.$n.(!empty($row['estimate'])?' (уточните количество)':'').' — '.$label;
            if (isset($row['title'])) $text.="\n".mb_substr($row['title'],0,90);
        }
        $buttons=[]; $nav=[];
        if ($page) $nav['prev']='← Назад';
        if ($page<$last) $nav['next']='Дальше →';
        if ($nav) $buttons[]=$nav;
        if ($last) $text.="\n\nСтраница ".($page+1).' из '.($last+1).'. Добавление относится ко всему списку.';
        $buttons[]=['accept'=>'Добавить в заявку','fix'=>'Исправить'];
        $buttons[]=['discard'=>'Отменить'];
        return $this->view($text,...$buttons);
    }
}
