<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ActiveUserCounter;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RecordActiveUser
{
    public function __construct(private readonly ActiveUserCounter $counter)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = rescue(fn () => $request->user(), report: false);
        if ($user instanceof User) {
            rescue(fn () => $this->counter->record($user));
        }

        return $response;
    }
}
