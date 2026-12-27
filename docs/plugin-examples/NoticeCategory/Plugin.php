<?php

namespace Plugin\NoticeCategory;

use App\Models\Ticket;
use App\Services\Plugin\AbstractPlugin;
use Illuminate\Support\Facades\Log;

class Plugin extends AbstractPlugin
{
    public function boot(): void
    {
        $this->listen('ticket.create.after', function (Ticket $ticket): void {
            if ($this->getConfig('active')) {
                Log::info('ticket.create.after', [
                    'plugin' => $this->getPluginCode(),
                    'ticket_id' => $ticket->getKey(),
                    'type' => $ticket::class,
                    'mark' => $this->getConfig('mark'),
                    'ratio' => $this->getConfig('ratio'),
                    'rules_type' => get_debug_type($this->getConfig('rules')),
                ]);
            }
        });
    }
}
