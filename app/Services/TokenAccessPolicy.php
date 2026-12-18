<?php

namespace App\Services;

use App\Models\PersonalAccessToken;
use App\Support\BrowserOrigin;
use Illuminate\Http\Request;

class TokenAccessPolicy
{
    public const MAX_DEPTH = 8;

    public function valid(PersonalAccessToken $token, Request $request): bool
    {
        if (! $token->tokenable?->is_active) {
            return false;
        }
        $owner = [$token->tokenable_type, (string) $token->tokenable_id];
        for ($depth = 0; $depth <= self::MAX_DEPTH; $depth++) {
            if ([$token->tokenable_type, (string) $token->tokenable_id] !== $owner
                || ($token->expires_at && $token->expires_at->lte(now()))) {
                return false;
            }
            if ($token->allowed_origins) {
                $origin = BrowserOrigin::normalize((string) $request->header('Origin', ''));
                if ($origin === null || ! in_array($origin, $token->allowed_origins, true)) {
                    return false;
                }
            }
            if (! $token->parent_token_id) {
                return true;
            }
            $token = PersonalAccessToken::find($token->parent_token_id);
            if (! $token) {
                return false;
            }
        }

        return false;
    }
}
