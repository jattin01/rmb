<?php

namespace App\Http\Controllers\DriverApi;

use App\Http\Controllers\Controller;
use App\Models\DriverNotification;
use Illuminate\Http\Request;

/**
 *   GET  notifications?unread=1&page=      the list of the app, newest first
 *   POST notifications/{id}/read
 *   POST notifications/read-all
 */
class NotificationController extends Controller
{
    use Concerns;

    public function index(Request $request)
    {
        $driver = $this->driver($request);
        $page = DriverNotification::where('driver_id', $driver->id)
            ->when($request->boolean('unread'), fn ($q) => $q->whereNull('read_at'))
            ->latest('id')
            ->paginate(min((int) $request->query('perPage', 20), 50));

        return response()->json([
            'unread'        => DriverNotification::where('driver_id', $driver->id)->whereNull('read_at')->count(),
            'notifications' => collect($page->items())->map(fn (DriverNotification $n) => [
                'id'        => $n->id,
                'category'  => $n->category,
                'title'     => $n->title,
                'body'      => $n->body,
                'tripType'  => $n->trip_type,
                'tripId'    => $n->trip_id,
                'data'      => $n->data,
                'isRead'    => $n->read_at !== null,
                'createdAt' => $n->created_at?->toIso8601String(),
            ])->values(),
            'page' => ['current' => $page->currentPage(), 'last' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function read(Request $request, int $id)
    {
        $n = DriverNotification::where('driver_id', $this->driver($request)->id)->find($id);
        if (! $n) {
            return $this->error('NOT_FOUND', 'Notification not found.', 404);
        }
        $n->read_at ??= now();
        $n->save();

        return response()->json(['success' => true]);
    }

    public function readAll(Request $request)
    {
        $count = DriverNotification::where('driver_id', $this->driver($request)->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['success' => true, 'marked' => $count]);
    }
}
