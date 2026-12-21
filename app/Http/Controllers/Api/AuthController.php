<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email'    => 'required|email',
            'password' => 'required',
        ]);

        if (!auth()->attempt($credentials)) {
            return response()->json(['message' => 'Credenciales incorrectas'], 401);
        }

        $user = auth()->user()->load('roles', 'permissions', 'empresa', 'sucursalDefault');
        $token = $user->createToken('ventas-pos')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user'  => $this->formatUser($user),
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();
        return response()->json(['message' => 'Sesión cerrada']);
    }

    public function me(Request $request)
    {
        $user = $request->user()->load('roles', 'permissions', 'empresa', 'sucursalDefault');
        return response()->json(['user' => $this->formatUser($user)]);
    }

    /**
     * PUT /api/auth/perfil — el propio usuario cambia su nombre, correo y/o contraseña.
     * Cambiar correo o contraseña exige la contraseña actual. Al cambiar la contraseña
     * se cierran sus otras sesiones (los demás tokens), la actual sigue abierta.
     */
    public function actualizarPerfil(Request $request)
    {
        $user = $request->user();
        $data = $request->validate([
            'name'                  => ['required', 'string', 'max:255'],
            'email'                 => ['required', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password_actual'       => ['nullable', 'string'],
            'password'              => ['nullable', 'confirmed', Password::min(8)],
        ], [
            'email.unique'       => 'Ese correo ya lo usa otra cuenta.',
            'password.confirmed' => 'La confirmación no coincide con la contraseña nueva.',
            'password.min'       => 'La contraseña nueva debe tener al menos 8 caracteres.',
        ]);

        $cambiaCorreo = strcasecmp($data['email'], $user->email) !== 0;
        $cambiaPassword = !empty($data['password']);
        if (($cambiaCorreo || $cambiaPassword) && !Hash::check((string) ($data['password_actual'] ?? ''), $user->password)) {
            throw ValidationException::withMessages(['password_actual' => 'Tu contraseña actual no es correcta.']);
        }

        $user->name = $data['name'];
        $user->email = $data['email'];
        if ($cambiaPassword) {
            $user->password = Hash::make($data['password']);
        }
        $user->save();

        if ($cambiaPassword) {
            $actual = $user->currentAccessToken()?->id;
            $user->tokens()->when($actual, fn ($q) => $q->where('id', '!=', $actual))->delete();
        }

        return response()->json(['user' => $this->formatUser($user->fresh()->load('roles', 'permissions', 'empresa', 'sucursalDefault'))]);
    }

    private function formatUser($user): array
    {
        if ($user->is_superadmin) {
            return array_merge($user->toArray(), [
                'is_superadmin' => true,
                'roles'         => [],
                'permissions'   => [],
                'empresa'       => null,
            ]);
        }

        // Sucursales del usuario con su rol en cada una
        $sucursales = \Illuminate\Support\Facades\DB::table('usuario_sucursal as us')
            ->join('sucursales', 'sucursales.id', '=', 'us.sucursal_id')
            ->join('roles', 'roles.id', '=', 'us.role_id')
            ->where('us.user_id', $user->id)
            ->where('sucursales.activo', true)
            ->select('sucursales.id', 'sucursales.nombre', 'sucursales.es_principal', 'roles.name as rol')
            ->get();

        $modulos = $user->empresa
            ? $user->empresa->modulos()->where('activo', true)->pluck('modulo_key')
            : [];

        return array_merge($user->toArray(), [
            'roles'              => $user->getRoleNames(),
            'permissions'        => $user->getAllPermissions()->pluck('name'),
            'empresa'            => $user->empresa?->only(['id', 'nombre', 'slug']),
            'sucursal_activa'    => $user->sucursalDefault?->only(['id', 'nombre', 'es_principal']),
            'sucursales'         => $sucursales,
            'modulos_habilitados'=> $modulos,
        ]);
    }
}
