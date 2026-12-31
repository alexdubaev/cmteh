<?php
declare(strict_types=1);

namespace Cmteh\MaxBot;

require_once __DIR__.'/Company.php';

require_once __DIR__.'/ScanDialogue.php';
require_once __DIR__.'/ManagerDialogue.php';
require_once __DIR__.'/ManagerRelay.php';

final class Dialogue
{
    use ScanDialogue,ManagerDialogue;
    const SITE='https://cmteh.ru/';
    const BOT='id911018762027_1_bot';
    const MENU=['menu'=>'Меню'];
    const UPLOAD=[self::SITE.'parts-list'=>'Отправить файл на сайте'];
    private array $s;

    public function __construct(private \Closure $search,private \Closure $submit,private \Closure $infer) {}

    public function reply(array &$state,string $text='',string $payload='',array $attachment=[],?string $continuation=null): array
    {
        $this->s=&$state;
        if ($payload!=='') {
            $action=$state['actions'][$payload]??null;
            if ($action===null) return ['text'=>'Эта кнопка устарела. Используйте последнее сообщение или напишите «Меню».'];
            return $this->button($action);
        }
        if ($continuation!==null&&$this->deliverQuestion) {
            if (($state['mode']??'')==='manager'&&($state['desk']['ticket']??'')!==$continuation) {
                return $this->showQuestion('Уже есть другой черновик. Завершите его и повторите ответ. Текущее сообщение не добавлено.');
            }
            if (($state['mode']??'')!=='manager') $this->beginQuestion(null,$continuation);
        }
        if (($state['mode']??'')==='manager') return $this->addQuestion($text,$attachment);
        if ($attachment) {
            $sources=[];
            foreach ($attachment as $a) {
                $url=$a['payload']['url']??'';
                if (!in_array($a['type']??'',['image','file'],true)||!is_string($url)||!$url) continue;
                $ext=strtolower(pathinfo((string)($a['filename']??''),PATHINFO_EXTENSION));
                $sources[]=['url'=>$url,'ext'=>in_array($ext,['doc','ppt'],true)?$ext:''];
            }
            if ($sources) return $this->offerScan($sources);
            unset($state['sources'],$state['job']);
            return $this->view('Пришлите фото или документ со списком. Можно вставить текст.', ['discard'=>'Назад']);
        }
        $text=trim($text);

        if (preg_match('~^(?:/start|/menu|/cancel|меню|отмена|начать|привет|здравствуйте|добрый день)[!. ]*$~iu',$text)) return $this->button('menu');
        if (($state['mode']??'')==='fix') return $this->editScan($text);
        if (($state['mode']??'')==='scanning') {
            return $this->view('Ещё проверяю список. Дождитесь результата или отмените обработку.', ['discard'=>'Отменить']);
        }
        if (in_array($state['mode']??'',['offer','preview'],true)) {
            unset($state['job'],$state['sources'],$state['scan'],$state['mode']);
        }
        if (mb_strlen($text)>3000) return $this->offerScan([['text'=>$text]]);
        if ($text==='') return $this->view('Напишите артикул или вопрос.',self::MENU);
        $mode=$state['mode']??'';
        if (!in_array($mode,['phone','email','city','confirm'],true)&&
            preg_match('~^\d+\s+(?:шт\.?\s+)?[\p{L}]+[-./]?\d|\b[a-z]+\d+\b.*\b[a-z]+\d+\b~iu',$text)&&!preg_match('~[;\n\t]~',$text)) {
            return $this->offerScan([['text'=>$text]]);
        }
        if ($mode==='city') {
            if (!preg_match("~^[\p{L}][\p{L} .’'0-9-]{1,79}$~u",$text)) return $this->view('Напишите только название города.', ['get'=>'Назад']);
            return $this->contact($text);
        }
        if ($mode==='phone'||$mode==='email') return $this->confirm($mode,$text);
        if ($mode==='confirm') return $this->button('get');
        if ($mode==='get'&&preg_match('~^(доставка|доставка по россии|самовывоз)$~iuD',$text)) return $this->button(mb_strtolower($text)==='самовывоз'?'pickup':'delivery');
        if ($mode==='model'||$mode==='question') {
            $state['task']=trim(($state['check']??'').' '.mb_substr($text,0,500));
            unset($state['check']);
            return $this->fulfillment();
        }
        if ($mode==='qty'&&preg_match('~^([0-9]{1,5})\s*(шт\.?)?$~iu',$text,$m)) {
            if ($m[1]<1||$m[1]>9999) return $this->view('Введите количество от 1 до 9 999 штук.',self::MENU);
            return $this->review([[$state['selected'],(int)$m[1]]]);
        }
        if (preg_match('~^(список|оценить список|прайс)$~iu',$text)) return $this->button('list');
        if ($mode==='list'||preg_match('~[;\n\t]|^(?=[a-zA-Z0-9./_-]*\d)[a-zA-Z0-9./_-]+\s*[×* ]\s*\d+\s*(шт\.?)?$~iu',$text)) return $this->parseList($text);
        if (preg_match('~совместим|подойд[её]т|подходит|применим|аналог для~iu',$text)) {
            return $this->handoff(($mode==='qty'?$state['selected']['sku'].' ':'').$text,'Совместимость должен проверить специалист по модели и серийному номеру техники.');
        }
        if (preg_match('~^(?:сколько стоит|цена|есть ли|нужен|нужна|ищу|найди(?:те)?)\s+([0-9]{3,10})[?!. ]*$~iu',$text,$number)) return $this->find($number[1]);
        if (preg_match('~^(?:есть ли|нужен|нужна|ищу|найди(?:те)?)\s+((?:фильтр|насос|ремень|подшипник|втулка|прокладка|клапан|барабан)[^?!]*)[?!]*$~iu',$text,$part)) return $this->find($part[1]);
        foreach (preg_split('~[\s,!?]+~u',$text) as $token) {
            if (preg_match('~^(?=.*\d)(?=.*[a-z-])[a-z0-9./-]{3,48}$~iD',$token)) return $this->find($token);
        }
        if ($code=Company::lookup($text)) return $this->fact($code);
        if (preg_match('~менеджер|оператор|человек~iu',$text)) return $this->button('manager');
        if (preg_match('~[?]|^(?:как|есть ли|где|что|можно|когда|сколько|какой|подскажите|расскажите)\b~iu',$text)||$mode==='info') {
            $code=($this->infer)($text);
            if (isset(Company::TOPICS[$code])) return $this->fact($code);
            return $this->handoff($text,'У меня нет подтверждённого ответа. Передать вопрос специалисту?');
        }
        return $this->find($text);
    }

    private function button(string $action): array
    {
        if (in_array($action,['scan','accept','discard','fix','preview','next','prev'],true)) return $this->scanButton($action);
        if (str_starts_with($action,'desk-')) return $this->managerButton($action);
        if (str_starts_with($action,'faq-')) return $this->fact(substr($action,4));
        if (str_starts_with($action,'pick-')) return $this->card($this->s['choices'][(int)substr($action,5)]);
        switch ($action) {
            case 'menu':
                $this->s=[];
                return $this->view("Здравствуйте! Это СМ ТЕХНО.\n\nПомогу найти запчасти для спецтехники и узнать цену.\nНапишите артикул, например SU64596, или пришлите фото, Excel, PDF или другой список прямо в чат. Если номера нет, подберём по модели техники.",
                    ['app'=>'Открыть магазин'], ['search'=>'Найти запчасть','list'=>'Оценить список'],
                    ['model'=>'Подбор по модели или фото'], ['info'=>'О компании','manager'=>'Связь с менеджером']);
            case 'info':
                $rows=[];
                foreach (Company::TOPICS as $code=>[$title]) $rows['faq-'.$code]=$title;
                $this->s['mode']='info';
                return $this->view('Что хотите узнать? Выберите тему или напишите вопрос.', ...[...array_chunk($rows,2,true),self::MENU]);
            case 'search':
                $this->s['mode']='search';
                return $this->view('Введите артикул или название детали. Дефис в артикуле можно пропустить.',self::MENU);
            case 'list':
                $this->s['mode']='list';
                return $this->view("Прикрепите файл или фото прямо в чат. Можно вставить текст. Заголовки и порядок столбцов не важны.\nSU64596 × 2\nR130753 × 1",self::UPLOAD,self::MENU);
            case 'manager':
                if ($this->deliverQuestion) return $this->beginQuestion();
                $this->s['mode']='question';
                return $this->view('Напишите вопрос для менеджера. Можно также позвонить по номеру +7 (911) 921-22-14.',self::MENU);
            case 'check':
            case 'model':
                if ($action==='check') $this->s['check']=$this->s['selected']['sku'];
                $this->s['mode']='model';
                return $this->view('Напишите модель машины, серийный номер, если знаете, и какую деталь нужно заменить. Пришлите фото маркировки прямо в чат.',self::UPLOAD,self::MENU);
            case 'carry':
                if ($this->deliverQuestion) return $this->beginQuestion($this->s['question']);
                $this->s['task']=$this->s['question'];
                return $this->fulfillment();
            case 'one':
            case 'two':
                return $this->review([[$this->s['selected'],$action==='one'?1:2]]);
            case 'get':
                return $this->fulfillment();
            case 'delivery':
                $this->s['mode']='city';
                return $this->view('В какой город отправить заказ? Напишите название города.', ['get'=>'Изменить способ получения'],self::MENU);
            case 'pickup':
                return $this->contact('Самовывоз со склада в Санкт-Петербурге');
            case 'phone':
            case 'email':
                $this->s['mode']=$action;
                return $this->view(($action==='phone'?'Напишите номер телефона для звонка.':'Напишите email для ответа.')."\nПеред отправкой вы сможете проверить заявку.", [self::SITE.'privacy'=>'Политика конфиденциальности'],['get'=>'Назад'],['menu'=>'Отменить']);
            case 'send':
                if ($this->s['mode']!=='confirm'||$this->s['policy']!==\Cmteh\Privacy::VERSION) return $this->fulfillment();
                $result=($this->submit)($this->lead());
                if (!($result['status']===200 && isset($result['body']['id']))) {
                    return $this->view("Отправка не подтверждена. Попробуйте ещё раз или позвоните по номеру +7 (911) 921-22-14.",['send'=>'Повторить отправку'],['menu'=>'Отменить']);
                }
                $remaining=$this->s['scan']??null;
                $this->s=[];
                if ($remaining) {
                    $this->s['scan']=$remaining;
                    return $this->view('Заявка принята. Номер — '.$result['body']['id'].'. Продолжить со следующими позициями?', ['preview'=>'Остаток списка'],self::MENU);
                }
                return $this->view("Спасибо, заявка принята! Менеджер проверит условия и свяжется с вами.\nНомер заявки — ".$result['body']['id'],self::MENU);
        }
        throw new \LogicException('Unknown action');
    }

    private function confirm(string $mode,string $text): array
    {
        $ok=$mode==='phone'?preg_match('~^\+?[0-9 ()-]{7,32}$~D',$text)&&preg_match('~^\d{7,15}$~',preg_replace('~\D~','',$text)):filter_var($text,FILTER_VALIDATE_EMAIL);
        if (!$ok) return $this->view($mode==='phone'?'Проверьте номер телефона.':'Проверьте адрес электронной почты.', ['get'=>'Назад'],self::MENU);
        $this->s['leadContact']=[$mode=>$text];
        $this->s['mode']='confirm';
        $this->s['key']=\Cmteh\LeadInput::uuid();
        $this->s['policy']=\Cmteh\Privacy::VERSION;
        return $this->view("Проверьте заявку\n".$this->summary()."\n".$this->s['city']."\nКонтакт — ".$text."\n\nНажимая «Согласен, отправить», вы соглашаетесь на обработку персональных данных для ответа на заявку.",
            [self::SITE.'privacy'=>'Политика конфиденциальности'],['send'=>'Согласен, отправить'],['get'=>'Изменить данные'],['menu'=>'Отменить']);
    }

    private function fact(string $code): array
    {
        [, $page, , $copy]=Company::TOPICS[$code];
        $this->s['mode']='info';
        return $this->view($copy, [self::SITE.$page=>'Подробнее на сайте'], ['search'=>'Найти запчасть','manager'=>'Менеджер'],['info'=>'Другие вопросы'],self::MENU);
    }

    private function handoff(string $text,string $reason): array
    {
        $this->s['mode']='';
        $this->s['question']=$this->deliverQuestion?$text:mb_substr($text,0,500);
        return $this->view($reason,['carry'=>'Передать вопрос'],['model'=>'Подбор по модели'],self::MENU);
    }

    private static function norm(string $sku): string
    {
        return preg_replace('~[^\p{L}0-9]~u','',mb_strtoupper($sku));
    }

    private function matches(string $query, bool $exactOnly=false): array
    {
        if (mb_strlen($query)>64 || mb_strlen($query)<2) return [];
        $products=($this->search)($query);
        $exact=array_values(array_filter($products,fn($p)=>self::norm($p['sku'])===self::norm($query)));
        return $exact ?: ($exactOnly ? [] : array_slice($products,0,5));
    }

    private function find(string $query): array
    {
        $rows=$this->matches($query);
        if (!$rows) return $this->handoff($query,'Совпадений в каталоге не нашёл. Проверим номер или подберём аналог?');
        if (count($rows)===1 && (!preg_match('~\d~',$query)||self::norm($query)===self::norm($rows[0]['sku']))) return $this->card($rows[0]);
        $this->s['choices']=$rows;
        $this->s['mode']='search';
        $buttons=[];
        $text='Выберите подходящую деталь или уточните запрос.';
        foreach ($rows as $i=>$row) {
            $text.="\n".($i+1).'. '.mb_substr($row['title'],0,110).' — '.self::money($row['price']);
            $buttons[]=['pick-'.$i=>($i+1).'. '.$row['sku']];
        }
        $buttons[]=self::MENU;
        return $this->view($text,...$buttons);
    }

    private static function money(?float $price): string
    {
        return $price===null?'цена по запросу':number_format($price,round($price)===$price?0:2,',',' ').' ₽';
    }

    private function card(array $row): array
    {
        $this->s['selected']=$row;
        $this->s['mode']='qty';
        $status=match($row['availability_status']){
            'out_of_stock'=>'Нет в наличии', 'in_stock'=>'В наличии', default=>'Под заказ'
        };
        return $this->view($row['title']."\n".$row['brand'].' · '.$row['sku']."\n".self::money($row['price']).' · '.$status."\n\nСколько штук нужно? Введите количество или выберите ниже.",
            ['one'=>'1 шт.','two'=>'2 шт.'],['check'=>'Проверить совместимость'],[self::SITE.'product/'.rawurlencode($row['slug'])=>'Карточка и фото'],self::MENU);
    }

    private function parseList(string $text): array
    {
        $lines=preg_split('~[\n;]+~u',$text,-1,PREG_SPLIT_NO_EMPTY);
        if (count($lines)>50) return $this->offerScan([['text'=>$text]]);
        $items=[];
        foreach ($lines as $line) {
            if (!preg_match('~^([\p{L}0-9./_-]{2,64})(?:(?:\s*[xх×*]\s*|\s+|,\s*)([1-9]\d{0,3})\s*(?:шт\.?)?)?$~iuD',trim($line),$m)) {
                return $this->offerScan([['text'=>$text]]);
            }
            if (!preg_match('~[0-9]~',$m[1]) || (isset($m[2])&&ctype_digit($m[1]))) return $this->offerScan([['text'=>$text]]);
            $rows=$this->matches($m[1],true);
            if (!$rows&&!isset($m[2])&&preg_match('~^(.{2,})[хx]([1-9]\d{0,4})$~iuD',$m[1],$suffix)) {
                $rows=$this->matches($suffix[1],true);
                if (!$rows) return $this->offerScan([['text'=>$text]]);
                $m=$suffix;
            }
            $items[]=[count($rows)===1?$rows[0]:['sku'=>$m[1],'price'=>null,'manual'=>true],(int)($m[2]??1)];
        }
        return $this->review($items);
    }

    private function summary(): string
    {
        $sum=0; $pending=0; $lines=[];
        foreach ($this->s['items']??[] as [$row,$n]) {
            if ($row['price']===null) $pending++;
            $amount=$row['price']===null?null:$row['price']*$n;
            $sum+=$amount??0;
            $lines[]=$row['sku'].' × '.$n.' — '.(!empty($row['manual'])?'проверить номер':self::money($amount));
        }
        if ($sum>0) $lines[]=($pending?'По известным ценам':'По каталогу').' — '.self::money((float)$sum);
        if ($pending) $lines[]='Уточнить позиций — '.$pending;
        if (isset($this->s['task'])) $lines[]=trim($this->s['task']);
        return implode("\n",$lines);
    }

    private function review(array $new): array
    {
        $old=$this->s['items']??[];
        $this->s['items']=array_merge($old,$new);
        if (count($this->s['items'])>50||mb_strlen($this->summary())>2100) {
            $this->s['items']=$old;
            return $this->view('Весь список не помещается в одну заявку. Новые строки не добавлены. Пришлите полный список через форму.',self::UPLOAD,self::MENU);
        }
        $this->s['mode']='review';
        if (!empty($this->s['scan']['rows'])) {
            return $this->view("Первая часть заявки\n".$this->summary()."\nОсталось позиций — ".count($this->s['scan']['rows']).". Их можно оформить после этой заявки.",['get'=>'Уточнить срок и цену'],['preview'=>'Остаток списка'],self::MENU);
        }
        return $this->view("Состав заявки\n".$this->summary()."\nИтоговую стоимость и срок подтвердит менеджер.",['get'=>'Уточнить срок и цену'],['search'=>'Добавить деталь'],['menu'=>'Начать заново']);
    }

    private function fulfillment(): array
    {
        $this->s['mode']='get';
        unset($this->s['city'],$this->s['leadContact'],$this->s['key']);
        return $this->view('Как хотите получить заказ?', ['delivery'=>'Доставка по России'],['pickup'=>'Самовывоз со склада в Санкт-Петербурге'],self::MENU);
    }

    private function contact(string $city): array
    {
        $this->s['mode']='contact';
        $this->s['city']=$city;
        $msg='Стоимость доставки зависит от веса, габаритов и маршрута. Менеджер уточнит тариф.';
        if (str_starts_with($city,'Самовывоз')) $msg=Company::TOPICS['pickup'][3];
        elseif (preg_match('~^(санкт[- ]?петербург|спб|питер)$~iuD',$city)) {
            $sum=0;
            foreach ($this->s['items']??[] as [$row,$n]) $sum+=($row['price']??0)*$n;
            $msg=$sum>=30000?'По текущей сумме доставка по Санкт-Петербургу бесплатная.':'По Санкт-Петербургу доставка — 700 ₽, от 30 000 ₽ бесплатно.';
        }
        return $this->view($msg."\nКак удобнее получить ответ?", ['phone'=>'По телефону','email'=>'По email'],['get'=>'Изменить получение'],self::MENU);
    }

    private function lead(): array
    {
        if ($this->s['policy']!==\Cmteh\Privacy::VERSION) throw new \RuntimeException('consent revision changed');
        $items=[];
        foreach ($this->s['items']??[] as [$row,$qty]) $items[]=['article'=>$row['sku'],'quantity'=>$qty];
        return $this->s['leadContact']+[
            'name'=>'Клиент MAX','request_key'=>$this->s['key'],'request_items'=>$items,
            'delivery_city'=>$this->s['city'],'message'=>"Заявка из MAX\n".$this->s['city']."\n".$this->summary(),
            'page_url'=>'https://max.ru/'.self::BOT,'consent'=>true,
        ];
    }

    private function view(string $text,array ...$rows): array
    {
        $buttons=[]; $this->s['actions']=[];
        foreach ($rows as $row) {
            $line=[];
            foreach ($row as $action=>$label) {
                if ($action==='app') $btn=['type'=>'open_app','web_app'=>self::BOT];
                elseif (str_starts_with($action,self::SITE)) $btn=['type'=>'link','url'=>$action];
                else {
                    $nonce=bin2hex(random_bytes(12));
                    $this->s['actions'][$nonce]=$action;
                    $btn=['type'=>'callback','payload'=>$nonce];
                }
                $line[]=$btn+['text'=>$label];
            }
            $buttons[]=$line;
        }
        return ['text'=>$text,'attachments'=>[['type'=>'inline_keyboard','payload'=>['buttons'=>$buttons]]]];
    }
}
