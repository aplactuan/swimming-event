<?php

namespace App\Mail;

use App\Models\Competition;
use App\Models\Participant;
use App\Models\Team;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;

class TeamRegistrationReceived extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * Create a new message instance for a team that registered swimmers through the public form.
     *
     * @param  Collection<int, Participant>  $participants
     */
    public function __construct(
        public Competition $competition,
        public Team $team,
        public Collection $participants,
    ) {
        $this->afterCommit();
    }

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $swimmerCount = $this->participants->count();
        $swimmers = Str::plural('swimmer', $swimmerCount);

        return new Envelope(
            subject: "Team registration: {$this->team->name} added {$swimmerCount} {$swimmers} – {$this->competition->name}",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            markdown: 'mail.registrations.team',
        );
    }
}
