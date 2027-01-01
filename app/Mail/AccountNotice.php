<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

// Письмо-копия уведомления (договор присоединения, начисление подписей): те же тексты, что в Telegram
class AccountNotice extends Mailable
{
    use Queueable, SerializesModels;

    public $data;

    // $data: locale, type, title, text|null, name, url
    public function __construct(array $data)
    {
        $this->data = $data;
        $this->locale($data['locale']);
    }

    public function build()
    {
        return $this->subject($this->data['title'])->view('emails.notice', ['mail' => [
            'locale' => $this->data['locale'],
            'subject' => $this->data['title'],
            'heading' => $this->data['title'],
            'name' => $this->data['name'],
            'paragraphs' => array_filter([$this->data['text']]),
            'button' => __('notifications.mail.open'),
            'url' => $this->data['url'],
        ]]);
    }
}
