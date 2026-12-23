<?php

namespace App\Support;

use Illuminate\Http\Request;

class ClientIp
{
    /**
     * On Laravel Cloud, Cloudflare sets CF-Connecting-IP to the visitor's address and overwrites
     * anything the client sent. Elsewhere the header can be forged, so it is ignored.
     */
    public static function for(Request $request): ?string
    {
        $visitor = laravel_cloud() ? $request->header('CF-Connecting-IP') : null;

        return filter_var($visitor, FILTER_VALIDATE_IP) ?: $request->ip();
    }
}
