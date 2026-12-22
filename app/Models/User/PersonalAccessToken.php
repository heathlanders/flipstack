<?php

namespace App\Models\User;

use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;

class PersonalAccessToken extends SanctumPersonalAccessToken
{
    /**
     * Sanctum runs find($id) on whatever precedes the "|", so a bearer like "abc|x"
     * makes Postgres throw (invalid bigint) and the request 500s before the API
     * limiter counts it. Malformed ids resolve to no token instead.
     */
    public static function findToken($token)
    {
        if (str_contains($token, '|')) {
            $id = explode('|', $token, 2)[0];

            if (! ctype_digit($id) || strlen($id) > 18) {
                return null;
            }
        }

        return parent::findToken($token);
    }
}
