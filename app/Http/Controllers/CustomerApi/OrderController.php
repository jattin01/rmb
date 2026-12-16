<?php

namespace App\Http\Controllers\CustomerApi;

use App\Http\Controllers\Controller;
use App\Services\CustomerApp\CustomerOrders;
use Illuminate\Http\Request;

/**
 * The orders of the signed-in customer (an order of another customer answers 404, as if it did not exist).
 *
 *   GET orders?status=today|upcoming|active|completed|cancelled|all&query=&page=&pageSize=
 *   GET orders/{id}                 the card, the project, the forecast and every trip with its stages
 *   GET orders/{id}/tracking        trucks and pumps: stage, position on the map, arrival time
 *   GET orders/{id}/operations      assigned trucks, pumps and technician, and the progress on the site
 *   GET orders/{id}/quality-check   the slump, temperature, cubes and remarks recorded by the QC technician
 */
class OrderController extends Controller
{
    use Concerns;

    private const TABS = ['today', 'upcoming', 'active', 'completed', 'cancelled', 'all'];

    public function __construct(private CustomerOrders $orders) {}

    public function index(Request $request)
    {
        return $this->guard(function () use ($request) {
            $data = $this->check($request, [
                'status' => ['nullable', 'string', 'in:' . implode(',', self::TABS)], 'query' => ['nullable', 'string', 'max:100'],
                'page' => ['nullable', 'integer', 'min:1'], 'pageSize' => ['nullable', 'integer', 'min:1', 'max:50'],
            ]);
            $page = (int) ($data['page'] ?? 1);
            $size = (int) ($data['pageSize'] ?? 20);
            $result = $this->orders->list($this->customer($request), $data['status'] ?? 'all', $data['query'] ?? null, $page, $size);

            return response()->json(['items' => $result['items'], 'page' => $page, 'pageSize' => $size, 'total' => $result['total'], 'isEmpty' => $result['total'] === 0]);
        });
    }

    public function show(Request $request, int $orderId)
    {
        return $this->withOrder($request, $orderId, fn ($order) => response()->json($this->orders->detail($order)));
    }

    public function tracking(Request $request, int $orderId)
    {
        return $this->withOrder($request, $orderId, fn ($order) => response()->json($this->orders->tracking($order)));
    }

    public function operations(Request $request, int $orderId)
    {
        return $this->withOrder($request, $orderId, fn ($order) => response()->json($this->orders->operations($order)));
    }

    public function qualityCheck(Request $request, int $orderId)
    {
        return $this->withOrder($request, $orderId, fn ($order) => response()->json($this->orders->qualityCheck($order)));
    }

    private function withOrder(Request $request, int $orderId, callable $fn)
    {
        return $this->guard(function () use ($request, $orderId, $fn) {
            $order = $this->orders->find($this->customer($request), $orderId);

            return $order ? $fn($order) : $this->error('ORDER_NOT_FOUND', 'This order is not on your list.', 404);
        });
    }
}
