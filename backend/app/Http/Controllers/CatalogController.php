<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\CityVehicleType;
use App\Models\Document;
use App\Models\DocumentLabel;
use App\Models\Fleet;
use App\Models\RideType;
use App\Models\VehicleType;
use App\Support\RideCatalog;
use App\Services\VehicleFamilyImageService;
use Illuminate\Http\Request;

/**
 * Read-only catalog endpoints used by the driver mobile app during
 * registration. Auth-required (so anonymous probes don't enumerate the
 * catalog), but no admin role — any signed-in user can call these.
 */
class CatalogController extends Controller
{
    public function rideTypes(Request $request)
    {
        $rows = RideType::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name', 'description', 'sort_order']);

        return response()->json(['data' => $rows]);
    }

    public function vehicleTypes(Request $request, VehicleFamilyImageService $imageService)
    {
        $cityId = $request->query('city_id') ? (int) $request->query('city_id') : null;
        $requestedPlatform = $request->header('X-Platform') ?: $request->input('platform');
        $familyImagesMap = $imageService->preloadForPlatform();

        $rows = VehicleType::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(function (VehicleType $row) use ($cityId, $requestedPlatform, $familyImagesMap, $imageService) {
                $displayName = trim($row->name);
                $preloaded = $familyImagesMap?->get(strtolower($displayName), collect());
                $imagePayload = $imageService->resolveForVehicle(
                    $cityId,
                    $displayName,
                    $requestedPlatform,
                    preloadedImages: $preloaded
                );

                return [
                    'id' => $row->id,
                    'name' => $row->name,
                    'images' => $imagePayload['images'],
                    'image_url' => $imagePayload['image_url'],
                    'map_marker_url' => $imagePayload['map_marker_url'],
                ];
            });

        return response()->json(['data' => $rows]);
    }

    public function cities(Request $request)
    {
        $rows = City::query()
            ->select(['id', 'name', 'country_code'])
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $rows]);
    }


    public function driverRideProducts(City $city)
    {
        // The catalogue is global now (it lives in ride_types). The {city} stays
        // in the URL so the shipped driver app keeps working unchanged.
        return response()->json([
            'scopes' => RideCatalog::tree(onlyActive: true),
            // Presentation metadata also covers approved services currently switched off.
            // Keep the bookable scopes above filtered exactly as before.
            'service_artwork' => collect(RideCatalog::tree(onlyActive: false))
                ->flatMap(fn (array $scope) => $scope['modes'])
                ->unique('mode')
                ->map(fn (array $mode) => collect($mode)->only(['mode', 'name', 'display_name', 'image_url'])->all())
                ->values()->all(),
        ]);
    }


    public function cityVehicles(Request $request, City $city, VehicleFamilyImageService $imageService)
    {
        $data = $request->validate([
            'mode' => ['sometimes', 'in:private'],
            'vehicle_type_id' => ['required_unless:mode,private', 'integer', 'exists:vehicle_types,id'],
        ]);

        $requestedPlatform = $request->header('X-Platform') ?: $request->input('platform');
        $familyImagesMap = $imageService->loadMapForCity($city->id);

        $rows = CityVehicleType::query()
            ->where('city_id', $city->id)
            ->when(isset($data['vehicle_type_id']), fn ($q) => $q->where('vehicle_type_id', $data['vehicle_type_id']))
            ->when(isset($data['mode']), fn ($q) => $q->with('rideType', 'outstationPackages')
                ->whereHas('vehicleType', fn ($type) => $type->where('is_active', true)))
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get(['id', 'city_id', 'ride_type_id', 'vehicle_type_id', 'display_name', 'max_people', 'luggage_capacity'])
            ->filter(fn ($row) => !isset($data['mode']) || $row->rideType?->resolvedMode() === RideType::MODE_PRIVATE)
            ->values()
            ->map(function (CityVehicleType $row) use ($city, $requestedPlatform, $familyImagesMap, $imageService, $data) {
                $displayName = trim($row->display_name);
                $preloaded = $familyImagesMap->get(strtolower($displayName), collect());
                $imagePayload = $imageService->resolveForVehicle(
                    $city->id,
                    $displayName,
                    $requestedPlatform,
                    preloadedImages: $preloaded
                );

                return [
                    'id' => $row->id,
                    ...(isset($data['mode']) ? [
                        'local_enabled' => !$row->rideType->isOutstation() && $row->rideType->is_active_local,
                        'outstation_enabled' => $row->rideType->is_active_outstation,
                        'packages' => $row->outstationPackages->filter(fn ($p) => $p->is_active && $p->hasFare())
                            ->map(fn ($p) => $p->only('id', 'name'))->values(),
                    ] : []),
                    'city_id' => $row->city_id,
                    'ride_type_id' => $row->ride_type_id,
                    'vehicle_type_id' => $row->vehicle_type_id,
                    'display_name' => $row->display_name,
                    'max_people' => (int) $row->max_people,
                    'luggage_capacity' => (int) $row->luggage_capacity,
                    'images' => $imagePayload['images'],
                    'image_url' => $imagePayload['image_url'],
                    'map_marker_url' => $imagePayload['map_marker_url'],
                ];
            });

        return response()->json(['data' => $rows]);
    }

    public function fleets(Request $request)
    {
        $query = Fleet::query()->where('is_active', true);
        if ($cityId = $request->query('city_id')) {
            $query->where('city_id', (int) $cityId);
        }

        $rows = $query
            ->select(['id', 'name', 'city_id'])
            ->orderBy('name')
            ->get();

        return response()->json(['data' => $rows]);
    }


    public function documents(Request $request)
    {
        // Default to the driver-document slice — the driver app shouldn't see
        // car-rental-only catalog rows. Caller can override with ?category=…
        // A registered driver gets their own type's documents. Before
        // registering, the app says which sign-up it is (?driver_type=carpool).
        $type = $request->user()
            ? \App\Models\Driver::query()->where('user_id', $request->user()->id)->value('driver_type')
            : null;
        $type ??= $request->query('driver_type') === 'carpool' ? 'carpool' : 'commercial';

        $rows = Document::query()
            ->with('labels')
            ->forDrivers()
            ->forDriverType($type)
            ->orderBy('id')
            ->get()
            ->map(fn (Document $d) => [
                'id' => $d->id,
                'name' => $d->name,
                'no_of_images' => (int) $d->no_of_images,
                'category' => $d->category,
                'required' => $d->required,
                'document_type' => $d->document_type,
                'gallery_restricted' => (bool) $d->gallery_restricted,
                'instructions' => $d->instructions,
                'status' => $d->status,
                'labels' => $d->labels->map(fn (DocumentLabel $l) => [
                    'id' => $l->id,
                    'label' => $l->label,
                    'label_type' => $l->label_type,
                    'mandatory' => (bool) $l->mandatory,
                    'sort_order' => (int) $l->sort_order,
                ])->all(),
            ]);

        return response()->json(['data' => $rows]);
    }
}
