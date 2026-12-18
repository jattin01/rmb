<?php

namespace App\Services\DriverApp;

use App\Models\Driver;
use App\Models\LiveOrder;

/**
 * Which QC technician looks after a live order. An authorised user (Dispatch) picks him in the order's Stages box; he then sees
 * the order in the driver app and is told. Who may assign is a setting: config('driver_app.qc.assign_roles').
 */
class QcAssignment
{
    /** @return string[] the role names that may assign a technician */
    public static function roles(): array
    {
        return (array) config('driver_app.qc.assign_roles', []);
    }

    public static function canAssign($user): bool
    {
        return $user && in_array($user->role?->name, self::roles(), true);
    }

    /** @return array<int, array{id:int, name:string}> the active QC technicians of the order's company */
    public static function technicians(LiveOrder $order): array
    {
        return Driver::where('user_role', DriverTrips::ROLE_QC)->where('status', 'Active')->where('group_company_id', $order->group_company_id)
            ->orderBy('name')->get(['id', 'name'])->map(fn ($d) => ['id' => (int) $d->id, 'name' => trim((string) $d->name)])->all();
    }

    /** Every active truck trip of the order is complete: nothing is left for a technician to look after. */
    public static function finished(LiveOrder $order): bool
    {
        $trips = \App\Models\LiveOrderSchedule::where('order_id', $order->id)->where('status', 'Active')->get();

        return $trips->isNotEmpty() && $trips->every(fn ($t) => DriverTrips::currentStage($t) === DriverTrips::COMPLETED);
    }

    /**
     * Gives the order to a technician (null: nobody). The new technician is told, and one who was taken off it too.
     *
     * @return string|null null when done, else why it was refused
     */
    public function assign(LiveOrder $order, ?int $technicianId): ?string
    {
        if (self::finished($order)) {
            return 'The order is finished: its QC technician can no longer be changed.';
        }
        $technician = null;
        if ($technicianId) {
            $technician = Driver::where('user_role', DriverTrips::ROLE_QC)->where('status', 'Active')
                ->where('group_company_id', $order->group_company_id)->find($technicianId);
            if (! $technician) {
                return 'Choose an active QC technician of this company.';
            }
        }

        $before = $order->qc_technician_id ? (int) $order->qc_technician_id : null;
        $after = $technician ? (int) $technician->id : null;
        if ($before === $after) {
            return null;
        }

        $order->forceFill(['qc_technician_id' => $after])->save();

        $notifier = app(DriverNotifier::class);
        if ($before) {
            $notifier->qcAssignment($before, $order, false);
        }
        if ($after) {
            $notifier->qcAssignment($after, $order, true);
        }

        return null;
    }
}
