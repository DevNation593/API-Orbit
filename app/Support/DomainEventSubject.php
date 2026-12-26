<?php

namespace App\Support;

use App\Events\ContactCreated;
use App\Events\DealStageChanged;
use App\Events\LeadCreated;
use App\Events\QuoteAccepted;
use App\Events\TaskCompleted;
use Illuminate\Database\Eloquent\Model;

final class DomainEventSubject
{
    public static function of(ContactCreated|LeadCreated|DealStageChanged|TaskCompleted|QuoteAccepted $event): Model
    {
        return match (true) {
            $event instanceof ContactCreated => $event->contact,
            $event instanceof LeadCreated => $event->lead,
            $event instanceof TaskCompleted => $event->task,
            $event instanceof QuoteAccepted => $event->quote,
            default => $event->deal,
        };
    }
}
