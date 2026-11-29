<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\BrowserSession;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Presents browser metadata without exposing a session credential. */
class BrowserSessionResource extends JsonResource
{
    /** @return array<string, bool|string|null> */
    public function toArray(Request $request): array
    {
        /** @var BrowserSession $session */
        $session = $this->resource;

        return [
            'public_id' => $session->public_id,
            'is_current' => $session->public_id === $request->session()->get(BrowserSession::SESSION_KEY),
            'ip_address' => $session->ip_address,
            'device' => $session->user_agent_summary,
            'signed_in_at' => $session->authenticated_at->toIso8601String(),
            'last_activity_at' => $session->last_activity_at->toIso8601String(),
        ];
    }
}
