<?php

namespace App\Console\Commands;

use App\Jobs\SendWhatsappMessage;
use App\Models\WhatsappMessage;
use Illuminate\Console\Command;

/**
 * WhatsApp W2: sends messages left waiting (the PHP process that should have sent them after the response stopped
 * early, or no queue worker ran), and marks a send that was interrupted mid-way as failed - it may or may not have
 * reached the customer, so it is not sent again by itself. Safe to run any time, e.g. every few minutes from cron.
 */
class WhatsappSendPending extends Command
{
    protected $signature = 'whatsapp:send-pending {--older-than=60 : Only messages waiting at least this many seconds}';

    protected $description = 'Send WhatsApp messages still waiting to be sent, and mark interrupted ones as failed';

    public function handle(): int
    {
        $interrupted = WhatsappMessage::where('status', WhatsappMessage::STATUS_SENDING)
            ->where('updated_at', '<', now()->subMinutes(10))->get();
        foreach ($interrupted as $message) {
            $message->markFailed(null, 'Sending was interrupted. Check the chat on your phone before sending again.');
        }

        $waiting = WhatsappMessage::where('status', WhatsappMessage::STATUS_QUEUED)
            ->where('created_at', '<=', now()->subSeconds(max(0, (int) $this->option('older-than'))))
            ->orderBy('id')->pluck('id');
        foreach ($waiting as $id) {
            SendWhatsappMessage::dispatchSync($id);
        }

        $this->info("Sent {$waiting->count()} waiting message(s); marked {$interrupted->count()} interrupted message(s) as failed.");

        return self::SUCCESS;
    }
}
