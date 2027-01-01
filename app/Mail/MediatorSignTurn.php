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
        $reminder = $this->data['reminder'];
        $subject = __($reminder ? 'notifications.mediator_turn.subject_reminder' : 'notifications.mediator_turn.subject', ['title' => $this->data['title']]);
        $noSignatures = $this->data['no_signatures'];

        return $this->subject($subject)->view('emails.notice', ['mail' => [
            'locale' => $this->data['locale'],
            'subject' => $subject,
            'heading' => __($reminder ? 'notifications.mediator_turn.heading_reminder' : 'notifications.mediator_turn.heading'),
            'name' => $this->data['name'],
            'paragraphs' => [__('notifications.mediator_turn.text')],
            'box_title' => $this->data['title'],
            'box_note' => $this->data['created_at'] ? __('notifications.mediator_turn.created', ['date' => $this->data['created_at']]) : null,
            'alert' => $noSignatures ? __('notifications.mediator_turn.no_signatures') : null,
            'button' => __($noSignatures ? 'notifications.mediator_turn.button_topup' : 'notifications.mediator_turn.button'),
            'url' => $this->data['url'],
        ]]);
    }
}
