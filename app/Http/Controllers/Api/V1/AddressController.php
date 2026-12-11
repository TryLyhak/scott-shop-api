<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AddressRequest;
use App\Http\Resources\AddressResource;
use App\Models\Address;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class AddressController extends Controller
{
    // The most addresses one customer can save
    private const MAX_ADDRESSES = 10;

    // GET /api/v1/addresses  (needs a login). The default address comes first.
    public function index(Request $request): AnonymousResourceCollection
    {
        $addresses = $request->user()->addresses()->orderByDesc('is_default')->orderBy('id')->get();

        return AddressResource::collection($addresses);
    }

    // POST /api/v1/addresses
    public function store(AddressRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user->addresses()->count() >= self::MAX_ADDRESSES) {
            return response()->json(['message' => __('shop.address.limit', ['max' => self::MAX_ADDRESSES])], 422);
        }

        $data = $request->validated();

        $address = DB::transaction(function () use ($user, $data) {
            // The first address is always the default one
            $makeDefault = ($data['is_default'] ?? false) || ! $user->addresses()->exists();

            if ($makeDefault) {
                $user->addresses()->update(['is_default' => false]);
            }

            return $user->addresses()->create([...$data, 'is_default' => $makeDefault]);
        });

        return response()->json([
            'message' => __('shop.address.saved'),
            'data' => new AddressResource($address),
        ], 201);
    }

    // PATCH /api/v1/addresses/{address}
    public function update(AddressRequest $request, int $address): JsonResponse
    {
        $record = $this->ownAddress($request, $address);
        $data = $request->validated();

        DB::transaction(function () use ($request, $record, $data) {
            if (($data['is_default'] ?? false) === true) {
                $request->user()->addresses()->where('id', '!=', $record->id)->update(['is_default' => false]);
            }

            // A default address cannot simply be switched off: choose another address as the default instead
            if (($data['is_default'] ?? null) === false && $record->is_default) {
                unset($data['is_default']);
            }

            $record->update($data);
        });

        return response()->json([
            'message' => __('shop.address.updated'),
            'data' => new AddressResource($record->fresh()),
        ]);
    }

    // PATCH /api/v1/addresses/{address}/default
    public function setDefault(Request $request, int $address): JsonResponse
    {
        $record = $this->ownAddress($request, $address);

        DB::transaction(function () use ($request, $record) {
            $request->user()->addresses()->update(['is_default' => false]);
            $record->update(['is_default' => true]);
        });

        return response()->json([
            'message' => __('shop.address.default_updated'),
            'data' => AddressResource::collection(
                $request->user()->addresses()->orderByDesc('is_default')->orderBy('id')->get()
            ),
        ]);
    }

    // DELETE /api/v1/addresses/{address}
    public function destroy(Request $request, int $address): JsonResponse
    {
        $record = $this->ownAddress($request, $address);
        $wasDefault = $record->is_default;

        $record->delete();

        // If the default address was deleted, the newest remaining one becomes the default
        if ($wasDefault) {
            $request->user()->addresses()->latest('id')->first()?->update(['is_default' => true]);
        }

        return response()->json(['message' => __('shop.address.deleted')]);
    }

    // Finds an address only among this customer's own. Anything else gives a 404.
    private function ownAddress(Request $request, int $id): Address
    {
        return $request->user()->addresses()->findOrFail($id);
    }
}
