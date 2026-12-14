<?php

namespace App\Http\Controllers\DriverApi;

use App\Http\Controllers\Controller;
use App\Services\DriverApp\DriverAccount;
use App\Services\DriverApp\DriverTrips;
use Illuminate\Http\Request;

/**
 * The parts of the Cash order driver app that the Optimizer does not have: cash on delivery, delivery note signature, hand over of a
 * trip, chat with the office, support tickets, Firebase chat. The paths and the answers keep the shape of the Cash app, so no
 * screen of the app breaks: a list is empty, a step that cannot be done answers 409 NOT_AVAILABLE. The app never shows these
 * steps for an Optimizer trip (its nextAction is only start / finish_stage / none), so they are only a safety net.
 */
class UnusedController extends Controller
{
    use Concerns;

    private function notAvailable(string $what)
    {
        return $this->error('NOT_AVAILABLE', $what . ' is not used here. Ask Dispatch.', 409);
    }

    // ---------------------------------------------------------------- profile

    /** There is no available / not available switch: every driver with a trip is available. */
    public function availability(Request $request, DriverAccount $account)
    {
        return response()->json(['driver' => $account->profile($this->driver($request))]);
    }

    // ---------------------------------------------------------------- cash on delivery, delivery note

    public function payment(Request $request, int $id)
    {
        return response()->json(['payment' => ['method' => 'prepaid', 'status' => 'not_required', 'currency' => 'AED', 'label' => 'Nothing to collect', 'allowedNow' => false]]);
    }

    public function storePayment(Request $request, int $id)
    {
        return $this->notAvailable('Cash on delivery');
    }

    public function cash()
    {
        return response()->json(['currency' => 'AED', 'total' => 0, 'cash' => 0, 'cheques' => 0, 'items' => []]);
    }

    public function pod(Request $request, int $id)
    {
        return $this->notAvailable('The delivery note signature');
    }

    public function deliveryNote(Request $request, int $id)
    {
        return $this->error('NOT_AVAILABLE', 'There is no delivery note for this trip.', 404);
    }

    public function deliveryNotePage(string $no)
    {
        return response()->json(['code' => 'NOT_AVAILABLE', 'message' => 'There is no delivery note.'], 404);
    }

    // ---------------------------------------------------------------- hand over

    public function handoverOptions(Request $request, int $id, DriverTrips $trips)
    {
        return $this->guard(function () use ($request, $id, $trips) {
            $trip = $trips->find($this->driver($request), $id);
            if (! $trip) {
                return $this->error('TRIP_NOT_FOUND', 'This trip is not on your list.', 404);
            }

            return response()->json(['trip' => $trips->summary($trip), 'options' => []]);
        });
    }

    public function handover(Request $request, int $id)
    {
        return $this->notAvailable('Handing a trip over');
    }

    // ---------------------------------------------------------------- chat and support

    public function messages()
    {
        return response()->json(['items' => [], 'pollSeconds' => 5]);
    }

    public function sendMessage()
    {
        return $this->notAvailable('Chat with the office');
    }

    public function supportCategories()
    {
        return response()->json(['categories' => [], 'attachments' => ['maxFiles' => 0, 'maxSizeMb' => 0, 'extensions' => []]]);
    }

    public function tickets()
    {
        return response()->json(['items' => []]);
    }

    public function ticket(int $id)
    {
        return $this->error('NOT_FOUND', 'Ticket not found.', 404);
    }

    public function ticketAction()
    {
        return $this->notAvailable('Support tickets');
    }

    public function firebase()
    {
        return $this->notAvailable('Firebase chat');
    }
}
