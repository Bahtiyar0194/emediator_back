<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

// «Все стороны подписали — ждём вашу подпись» (и напоминание через сутки)
class MediatorSignTurn extends Mailable
{
    use Queueable, SerializesModels;

    public $data;

    public function __construct(array $data)
    {
        $this->data = $data;
        $this->locale($data['locale']);
    }

    public function build()
    {
        $key = $this->data['reminder'] ? 'notifications.mediator_turn.subject_reminder' : 'notifications.mediator_turn.subject';

        return $this->subject(__($key, ['title' => $this->data['title']]))
            ->view('emails.mediator-sign-turn');
    }
}
