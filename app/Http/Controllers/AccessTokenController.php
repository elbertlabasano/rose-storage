<?php

namespace App\Http\Controllers;

use App\Models\PersonalAccessToken;
use App\Services\TokenAccessPolicy;
use App\Support\BrowserOrigin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccessTokenController extends Controller
{
    private const ABILITIES = [
        'buckets:read',
        'buckets:write',
        'objects:read',
        'objects:write',
        'objects:delete',
        'tokens:manage',
    ];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['sometimes', Rule::in(['active', 'expired', 'all'])],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $query = $request->user()->tokens();
        if (($filters['status'] ?? 'all') === 'active') {
            $query->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
        } elseif (($filters['status'] ?? 'all') === 'expired') {
            $query->where('expires_at', '<=', now());
        }
        $tokens = $query->latest()->orderByDesc('id')->paginate(50);
        $current = $request->user()->currentAccessToken();
        $maxSeconds = max(60, (int) config('sanctum.token_max_seconds', 31536000));
        if (! $current->can('*') && $current->expires_at) {
            $maxSeconds = min($maxSeconds, max(0, (int) now()->diffInSeconds($current->expires_at, false)));
        }

        return response()->json([
            'data' => $tokens->getCollection()->map(fn (PersonalAccessToken $token) => $this->summary($token)),
            'pagination' => [
                'current_page' => $tokens->currentPage(), 'last_page' => $tokens->lastPage(), 'total' => $tokens->total(),
            ],
            'meta' => [
                'server_now' => now()->toISOString(), 'current_token_id' => $current->id,
                'max_expiry_seconds' => $maxSeconds,
                'default_expiry_seconds' => min($maxSeconds, max(60, (int) config('sanctum.token_default_seconds', 86400))),
                'available_abilities' => array_values(array_filter(self::ABILITIES, fn ($ability) => $current->can($ability))),
                'inherited_origins' => $current->allowed_origins ?? [],
            ],
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request): JsonResponse
    {
        $maxSeconds = max(60, (int) config('sanctum.token_max_seconds', 31536000));

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'abilities' => ['required', 'array', 'min:1'],
            'abilities.*' => ['string', Rule::in(self::ABILITIES)],
            'expires_in' => ['sometimes', 'required', 'prohibits:expires_at', 'integer', 'min:60', 'max:'.$maxSeconds],
            'expires_at' => ['bail', 'sometimes', 'required', 'prohibits:expires_in', 'string',
                'regex:/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D',
                'date', 'after:now'],
            'allowed_origins' => ['sometimes', 'array', 'max:20'],
            'allowed_origins.*' => ['bail', 'required', 'string', 'max:255', function ($attribute, $value, $fail) {
                if (BrowserOrigin::normalize($value) === null) {
                    $fail('Use an exact HTTP or HTTPS origin, for example https://app.example.com, without a path or wildcard.');
                }
            }],
        ]);

        $newToken = DB::transaction(function () use ($request, $data, $maxSeconds) {
            $parent = $request->user()->tokens()->whereKey($request->user()->currentAccessToken()->id)->lockForUpdate()->first();
            abort_unless($parent && app(TokenAccessPolicy::class)->valid($parent, $request), 401);
            $delegated = ! $parent->can('*');
            $abilities = array_values(array_unique($data['abilities']));
            if ($delegated && array_diff($abilities, $parent->abilities)) {
                throw ValidationException::withMessages(['abilities' => 'You can only delegate permissions held by your current token.']);
            }
            $origins = array_values(array_unique(array_map(
                fn ($origin) => BrowserOrigin::normalize($origin), $data['allowed_origins'] ?? []
            )));
            if ($parent->allowed_origins) {
                if ($origins && array_diff($origins, $parent->allowed_origins)) {
                    throw ValidationException::withMessages(['allowed_origins' => 'Allowed origins must stay within your current token’s origins.']);
                }
                $origins = $origins ?: $parent->allowed_origins;
            }
            $now = now();
            $default = min($maxSeconds, max(60, (int) config('sanctum.token_default_seconds', 86400)));
            $expiresAt = isset($data['expires_at']) ? Carbon::parse($data['expires_at'])->utc()
                : $now->copy()->addSeconds($data['expires_in'] ?? $default);
            if ($delegated && $parent->expires_at && $expiresAt->gt($parent->expires_at)) {
                if (isset($data['expires_in']) || isset($data['expires_at'])) {
                    throw ValidationException::withMessages(['expires_at' => 'A delegated token cannot outlive its parent token.']);
                }
                $expiresAt = $parent->expires_at->copy();
            }
            if ($expiresAt->lt($now->copy()->addSeconds(60)) || $expiresAt->gt($now->copy()->addSeconds($maxSeconds))) {
                throw ValidationException::withMessages(['expires_at' => 'Choose an expiry between one minute and the configured maximum lifetime.']);
            }
            if ($delegated) {
                $ancestor = $parent;
                $depth = 0;
                while ($ancestor->parent_token_id) {
                    $ancestor = PersonalAccessToken::findOrFail($ancestor->parent_token_id);
                    $depth++;
                    if ($depth >= TokenAccessPolicy::MAX_DEPTH) {
                        throw ValidationException::withMessages(['abilities' => 'Token delegation is too deep. Create a token from the dashboard instead.']);
                    }
                }
            }
            $newToken = $request->user()->createToken($data['name'], $abilities, $expiresAt);
            $newToken->accessToken->forceFill([
                'allowed_origins' => $origins ?: null,
                // Browser login tokens issue independent integration credentials.
                // Scoped tokens delegate a revocable, bounded chain instead.
                'parent_token_id' => $delegated ? $parent->id : null,
            ])->save();

            return $newToken;
        });

        return response()->json([
            'data' => $this->summary($newToken->accessToken),
            'token' => $newToken->plainTextToken,
            'warning' => 'Copy this token now. It will not be shown again.',
        ], 201)->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, PersonalAccessToken $token): JsonResponse
    {
        abort_unless(
            $token->tokenable_type === $request->user()::class
            && (int) $token->tokenable_id === (int) $request->user()->id,
            404
        );

        $token->delete();

        return response()->json(['message' => 'Access token and its delegated tokens revoked.'])->header('Cache-Control', 'private, no-store');
    }

    private function summary(PersonalAccessToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'abilities' => $token->abilities,
            'last_used_at' => $token->last_used_at,
            'expires_at' => $token->expires_at,
            'created_at' => $token->created_at,
            'allowed_origins' => $token->allowed_origins ?? [],
            'parent_token_id' => $token->parent_token_id,
            'status' => $token->expires_at && $token->expires_at->lte(now()) ? 'expired' : 'active',
            'expires_in' => $token->expires_at ? max(0, (int) now()->diffInSeconds($token->expires_at, false)) : null,
        ];
    }
}
