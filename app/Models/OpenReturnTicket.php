<?php

namespace App\Models;

use App\Services\ShipCapacityService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OpenReturnTicket extends Model
{
    protected $fillable = [
        'booking_id', 'return_date', 'status',
    ];

    protected $casts = [
        'return_date' => 'date',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /**
     * Schedules have no id on this table — resolve the schedule the return leg sails on.
     */
    public function schedule(): ?Schedule
    {
        if (! $this->return_date) {
            return null;
        }

        return Schedule::whereDate('departure_time', $this->return_date->toDateString())
            ->where('status', 'scheduled')
            ->orderBy('departure_time')
            ->first();
    }

    /**
     * Bind this open return to the sailing on its return date, if one exists
     * and master ship capacity still allows it. Safe to call repeatedly.
     */
    public function assignIfPossible(): bool
    {
        return DB::transaction(function (): bool {
            // Serialize assignments against the same daily fleet capacity.
            DB::table('master_ships')->orderBy('id')->lockForUpdate()->get(['id']);
            $ticket = self::query()->lockForUpdate()->findOrFail($this->id);
            if ($ticket->status !== 'open' || ! $ticket->return_date || ! $ticket->schedule()) {
                return false;
            }

            if (! app(ShipCapacityService::class)->canAllocate($ticket->return_date->toDateString())) {
                Log::warning('No remaining capacity for return ticket', ['open_return_ticket_id' => $ticket->id]);

                return false;
            }

            $assigned = $ticket->update(['status' => 'assigned']);
            $this->refresh();

            return $assigned;
        }, 3);
    }
}
