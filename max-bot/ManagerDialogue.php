<?php
declare(strict_types=1);

namespace Cmteh\MaxBot;

trait ManagerDialogue
{
    private ?\Closure $deliverQuestion=null;

    private ?string $managerRoute=null;

    public function connectManager(?\Closure $deliver,?string $route): void
    {
        $this->deliverQuestion=$deliver;
        $this->managerRoute=$route;
    }

    private function beginQuestion(?string $text=null,?string $ticket=null): array
    {
        if (!$this->deliverQuestion) return $this->managerUnavailable();
        unset($this->s['sources'],$this->s['job'],$this->s['leadContact'],$this->s['key'],$this->s['policy']);
        $this->s['mode']='manager';
        $this->s['desk']=['route'=>$this->managerRoute,'ticket'=>$ticket??strtoupper(bin2hex(random_bytes(5))),'messages'=>[]];
        if ($text!==null) return $this->addQuestion($text,[]);
        return $this->view("Напишите ".($ticket?'ответ по обращению №'.$ticket:'вопрос менеджеру').". Можно приложить фото или документы.\n\nСначала покажу черновик. Менеджер ответит прямо в этот чат.",
            ['desk-cancel'=>'Отменить']);
    }

    private function managerUnavailable(): array
    {
        return $this->view("Переписка с менеджером сейчас недоступна. Сообщение не отправлено. Позвоните по номеру +7 (911) 921-22-14 или напишите на info@cmteh.ru.", ['desk-cancel'=>'Назад']);
    }

    private function addQuestion(string $text,array $attachments): array
    {
        if (in_array(mb_strtolower(trim($text)),['/cancel','/menu','/start','меню','отмена'],true)&&!$attachments) {
            return $this->cancelQuestion();
        }
        $media=ManagerRelay::media($attachments);
        if ($media===null) {
            return $this->view("Это вложение не добавлено. Отправьте его как фото или файл. Остальной черновик сохранён.",['desk-show'=>'К черновику'],['desk-cancel'=>'Отменить']);
        }
        if (trim($text)!==''||$media) {
            $this->s['desk']['messages'][]=['id'=>bin2hex(random_bytes(16)),'text'=>trim($text),'media'=>$media];
        }
        return $this->showQuestion();
    }

    private function showQuestion(string $notice=''): array
    {
        $draft=$this->s['desk'];
        if (!$draft['messages']) return $this->beginQuestion(null,$draft['ticket']);
        $lines=[]; $photos=0; $files=0;
        foreach ($draft['messages'] as $message) {
            if ($message['text']!=='') $lines[]=$message['text'];
            foreach ($message['media'] as $item) {
                if ($item['type']==='image') $photos++;
                else $files++;
            }
        }
        $copy=implode("\n",$lines);
        if (mb_strlen($copy)>2800) $copy=mb_substr($copy,0,1350)."\n… Показана часть текста. Отправлю целиком …\n".mb_substr($copy,-1350);
        if ($photos) $copy.="\nФотографий — ".$photos;
        if ($files) $copy.="\nФайлов — ".$files;
        $status=$notice?:'Черновик для менеджера';
        return $this->view($status."\n\n".trim($copy)."\n\nМожете добавить текст или вложения. Нажимая «Отправить менеджеру», вы соглашаетесь передать эти сообщения и файлы сотрудникам СМ ТЕХНО для ответа в MAX.",
            ['desk-send'=>'Отправить менеджеру'],['desk-undo'=>'Убрать последнее','desk-cancel'=>'Отменить'],
            [self::SITE.'privacy'=>'Конфиденциальность']);
    }

    private function cancelQuestion(): array
    {
        unset($this->s['desk'],$this->s['mode']);
        if (!empty($this->s['items'])) return $this->review([]);
        return $this->view('Черновик удалён. Новых сообщений не отправлено.',self::MENU);
    }

    private function managerButton(string $action): array
    {
        if ($action==='desk-cart') {
            unset($this->s['desk']);
            return $this->review([]);
        }
        if ($action==='desk-cancel') return $this->cancelQuestion();
        if (!$this->deliverQuestion||empty($this->s['desk'])) return $this->managerUnavailable();
        if ($action==='desk-next') return $this->beginQuestion(null,$this->s['desk']['ticket']);
        if ($action==='desk-undo') array_pop($this->s['desk']['messages']);
        if ($action!=='desk-send'||!$this->s['desk']['messages']) return $this->showQuestion();
        $draft=&$this->s['desk'];
        $receipt=($this->deliverQuestion)($draft);
        if ($receipt!==true) {
            return $this->showQuestion('Отправка не подтверждена. Проверьте оставшиеся сообщения перед повторной отправкой или позвоните +7 (911) 921-22-14.');
        }
        $draft['messages']=[];
        $this->s['mode']='desk-sent';
        $options=[['desk-next'=>'Дополнить обращение']];
        if (!empty($this->s['items'])) $options[]=['desk-cart'=>'К заявке'];
        $options[]=self::MENU;
        return $this->view("Обращение №".$draft['ticket']." отправлено менеджеру. Ответ придёт сюда, в MAX.",...$options);
    }
}
