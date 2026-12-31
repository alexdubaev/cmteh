<?php
declare(strict_types=1);

namespace Cmteh\MaxBot;

use Cmteh\{Catalog,Database,Lead};
use PDO;

require_once __DIR__.'/Dialogue.php';

final class Shop
{
    private ?PDO $db=null;

    public function __construct(string $root)
    {
        require_once $root.'/config.php';
        require_once $root.'/extension/cmteh/system/Lead.php';
    }

    private function connect(): PDO
    {
        return $this->db??=Database::connectFromOpenCart();
    }

    public function search(string $query): array
    {
        $catalog=new Catalog($this->connect(),DB_PREFIX);
        $result=$catalog->products(['q'=>$query,'limit'=>10]);
        $rows=[];
        foreach ($result['products'] as $p) {
            $row=array_intersect_key($p,array_flip(['sku','slug','title','brand','availability_status']));
            $row['price']=($p['price_status']==='fixed'&&$p['currency']==='RUB')?$p['price']:null;
            $rows[]=$row;
        }
        return $rows;
    }

    public function batch(array $codes): array
    {
        $catalog=new Catalog($this->connect(),DB_PREFIX);
        return $catalog->checkList(array_map(fn($sku)=>['article'=>$sku,'quantity'=>1],$codes))['rows'];
    }

    public function submit(array $lead): array
    {
        return (new Lead($this->connect(),DB_PREFIX))->submit(json_encode($lead,JSON_THROW_ON_ERROR),
            $_SERVER['REMOTE_ADDR']??'127.0.0.1',['content-type'=>'application/json']);
    }
}

final class Transport
{
    const MAX='https://platform-api2.max.ru';
    const DEEPSEEK='https://api.deepseek.com/chat/completions';
    const YANDEX='https://ai.api.cloud.yandex.net/foundationModels/v1/completion';

    public static function request(string $url, string $authorization, ?array $body=null): array
    {
        $c=curl_init($url);
        curl_setopt_array($c,[
            CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT_MS=>1500,CURLOPT_TIMEOUT_MS=>4500,
            CURLOPT_HTTPHEADER=>['Authorization: '.$authorization,'Accept: application/json',
                'Content-Type: application/json','x-data-logging-enabled: false'],
        ]);
        if ($body!==null) curl_setopt($c,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
        $response=curl_exec($c);
        $status=curl_getinfo($c,CURLINFO_RESPONSE_CODE);
        if (!is_string($response)||$status<200||$status>=300) throw new \RuntimeException('HTTP '.$status);
        return json_decode($response,true,64,JSON_THROW_ON_ERROR);
    }

    public static function max(string $token,string $path,?array $body=null): array
    {
        return self::request(self::MAX.$path,$token,$body);
    }
}

final class Adviser
{
    public function __construct(private array $settings, private \Closure $quota, private \Closure $http) {}

    public function infer(string $question): ?string
    {
        // Never send a transcript, order, user ID, contact, file or other free-form text to the provider.
        $provider=$this->settings['provider']??'yandex';
        if (!in_array($provider,['deepseek','yandex'],true) || empty($this->settings['key'])
            || ($provider==='yandex' && empty($this->settings['folder'])) || mb_strlen($question)>260
            ||preg_match('~[\d@+:/]|телефон|звон|почт|зовут|мессендж|паспорт|меня|мой номер~iu',$question)) return null;
        $words=preg_split('~[^\p{L}]+~u',mb_strtolower($question),-1,PREG_SPLIT_NO_EMPTY);
        $allowed='как где какой какие когда кому у вас есть будет можно ли что вы во сколько со до по на в за при или и не без из сколько мне куда что надо чем для дней часы время утра вечера сегодня завтра днём днем вечером выходные субботу воскресенье будни выходным работает открыт открыты приехать приехали заехать забирать забрать самим самому самому лично получить отгрузить получение вывезти выдача отгрузка выдаёте выдаете привезти привезёте привезете привезут везете везёте шлёте шлете послать выслать высылаете доставить переслать посылку регион регионы другие города город страну россии россия по всей тк груз курьер курьером бесплатно платно стоимость стоит обойдется обойдётся налом картой расплатиться расплачиваться заплатить наличные деньги наличкой юрлицу юрлица организации закрывающие бумаги налог входит включен включён налогом договор документы выписать контакты набрать дозвониться связь электронной почте обмен обменять поменять сломалась сломалось вышла строя повреждение дефект неисправность деталь запчасть запчасти техника запчастями занимаетесь торгуете продаете продаёте есть запчастей машины техники трактора тракторам экскаватора комбайн виды найти определите идентифицировать определить артикул номера номер стерся стёрся нет фото фотографии подбор маркировка маркировки по шильдику шильдик';
        $tokens=array_slice(array_values(array_intersect($words,explode(' ',$allowed))),0,32);
        if (count($tokens)<2 || !($this->quota)()) return null;
        $labels=[];
        foreach (Company::TOPICS as $code=>[$title]) $labels[]=$code.' — '.$title;
        $prompt="Определи тему вопроса покупателя запчастей по ключевым словам. Ответь только кодом темы. Если непонятно, ответь unknown.\n".implode("\n",$labels);
        try {
            if ($provider==='deepseek') {
                $answer=($this->http)(Transport::DEEPSEEK,'Bearer '.$this->settings['key'],[
                    'model'=>'deepseek-flash','stream'=>false,'temperature'=>0,'max_tokens'=>24,
                    'thinking'=>['type'=>'disabled'],
                    'messages'=>[['role'=>'system','content'=>$prompt],['role'=>'user','content'=>implode(' ',$tokens)]],
                ]);
                $choice=$answer['choices'][0]??[];
                if (($choice['finish_reason']??null)!=='stop') return null;
                $code=trim($choice['message']['content']??'');
            } else {
                $answer=($this->http)(Transport::YANDEX,'Api-Key '.$this->settings['key'],[
                    'modelUri'=>'gpt://'.$this->settings['folder'].'/aliceai-llm-flash',
                    'completionOptions'=>['stream'=>false,'temperature'=>0,'maxTokens'=>'24'],
                    'messages'=>[['role'=>'system','text'=>$prompt],['role'=>'user','text'=>implode(' ',$tokens)]],
                ]);
                $code=trim($answer['result']['alternatives'][0]['message']['text']??'');
            }
            return isset(Company::TOPICS[$code])?$code:null;
        } catch (\Throwable) {
            error_log('CMTEH MAX: company classifier unavailable');
            return null;
        }
    }
}
