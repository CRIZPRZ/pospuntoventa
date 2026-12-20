<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DesktopLicenseException;
use App\Http\Controllers\Controller;
use App\Models\License;
use App\Services\DesktopLicenseService;
use Illuminate\Http\Request;

class DesktopLicenseController extends Controller
{
    public function __construct(
        private readonly DesktopLicenseService $service
    ) {
    }

    public function me(Request $request)
    {
        $empresa = $request->user()->empresa;

        if (! $empresa) {
            return response()->json(['message' => 'El usuario no pertenece a ninguna empresa.'], 422);
        }

        $license = $this->service->getOrCreateForEmpresa($empresa);

        return response()->json([
            'data' => array_merge(
                $this->service->buildResponse($license),
                [
                    'devices' => $license->devices()
                        ->where('is_active', true)
                        ->whereNull('revoked_at')
                        ->get([
                            'device_uuid',
                            'device_name',
                            'platform',
                            'app_version',
                            'last_seen_at',
                        ]),
                ]
            ),
        ]);
    }

    public function activate(Request $request)
    {
        $data = $request->validate([
            'device_uuid' => ['required', 'string', 'max:120'],
            'device_name' => ['required', 'string', 'max:120'],
            'fingerprint' => ['required', 'string', 'max:255'],
            'platform' => ['required', 'string', 'max:60'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        $empresa = $request->user()->empresa;

        if (! $empresa) {
            return response()->json(['message' => 'El usuario no pertenece a ninguna empresa.'], 422);
        }

        $license = $this->service->getOrCreateForEmpresa($empresa);
        $licenseResponse = $this->service->buildResponse($license);

        if (! $licenseResponse['access']['allowed']) {
            return response()->json([
                'data' => $licenseResponse,
            ]);
        }

        $device = $this->service->activateDevice($license, $data);

        return response()->json([
            'data' => $this->service->buildResponse($license->fresh(), $device),
        ]);
    }

    public function validateLicense(Request $request)
    {
        $data = $request->validate([
            'license_key' => ['required', 'string', 'max:80'],
            'device_uuid' => ['required', 'string', 'max:120'],
            'fingerprint' => ['nullable', 'string', 'max:255'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        $license = License::with('empresa.plan', 'empresa.modulos')
            ->where('license_key', $data['license_key'])
            ->first();

        if (! $license) {
            throw new DesktopLicenseException('invalid_license_key', 'La llave de licencia no es válida.');
        }

        $device = $this->service->validateDevice($license, $data['device_uuid'], $data['fingerprint'] ?? null, $data['app_version'] ?? null);

        return response()->json([
            'data' => $this->service->buildResponse($license->fresh(), $device),
        ]);
    }

    public function activateByEmail(Request $request)
    {
        $data = $request->validate([
            'license_key' => ['required', 'string', 'max:80'],
            'email' => ['required', 'email', 'max:190'],
            'device_uuid' => ['required', 'string', 'max:120'],
            'device_name' => ['required', 'string', 'max:120'],
            'fingerprint' => ['required', 'string', 'max:255'],
            'platform' => ['required', 'string', 'max:60'],
            'app_version' => ['nullable', 'string', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->service->activateDeviceByEmail($data),
        ]);
    }

    public function deactivateDevice(Request $request)
    {
        $data = $request->validate([
            'device_uuid' => ['required', 'string', 'max:120'],
        ]);

        $empresa = $request->user()->empresa;

        if (! $empresa) {
            return response()->json(['message' => 'El usuario no pertenece a ninguna empresa.'], 422);
        }

        $license = $this->service->getOrCreateForEmpresa($empresa);
        $device = $license->devices()
            ->where('device_uuid', $data['device_uuid'])
            ->where('is_active', true)
            ->whereNull('revoked_at')
            ->firstOrFail();

        $this->service->deactivateDevice($device);

        return response()->json([
            'message' => 'Dispositivo desvinculado correctamente.',
            'data' => $this->service->buildResponse($license->fresh()),
        ]);
    }
}
