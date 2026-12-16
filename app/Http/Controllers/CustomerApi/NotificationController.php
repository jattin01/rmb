<?php

namespace App\Http\Controllers\CustomerApi;

use App\Http\Controllers\Controller;
use App\Models\CustomerNotification;
use Illuminate\Http\Request;

/**
 *   GET   notifications?page=&pageSize=      the list, newest first
 *   POST  notifications/mark-all-read
 *   PATCH notifications/{id}                 mark one as read
 */
class NotificationController extends Controller
{
    use Concerns;

    public function index(Request $request)
    {
        $customer = $this->customer($request);
        $size = min(max((int) $request->query('pageSize', 20), 1), 50);
        $page = CustomerNotification::where('customer_id', $customer->id)->latest('id')->paginate($size);

        return response()->json([
            'items' => collect($page->items())->map(fn (CustomerNotification $n) => [
                'id' => (string) $n->id, 'title' => $n->title, 'message' => $n->body, 'date' => $n->created_at?->format('Y-m-d\TH:i:s'),
                'isRead' => $n->read_at !== null, 'category' => $n->category, 'orderId' => $n->order_id ? (string) $n->order_id : null,
            ])->values(),
            'unreadCount' => CustomerNotification::where('customer_id', $customer->id)->whereNull('read_at')->count(),
            'isEmpty' => $page->total() === 0, 'total' => $page->total(),
        ]);
    }

    public function markAllRead(Request $request)
    {
        $count = CustomerNotification::where('customer_id', $this->customer($request)->id)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['success' => true, 'marked' => $count]);
    }

    public function read(Request $request, int $id)
    {
        $n = CustomerNotification::where('customer_id', $this->customer($request)->id)->find($id);
        if (! $n) {
            return $this->error('NOT_FOUND', 'Notification not found.', 404);
        }
        $n->read_at ??= now();
        $n->save();

        return response()->json(['success' => true, 'id' => (string) $n->id, 'isRead' => true]);
    }
}
