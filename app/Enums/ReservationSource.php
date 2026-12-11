<?php

namespace App\Enums;

use App\Models\Branch;

enum ReservationSource: string
{
    case WalkIn = 'walk_in';
    case Phone = 'phone';
    case Website = 'website';
    case Ota = 'ota';
    case Agent = 'agent';
    case Corporate = 'corporate';
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case TikTok = 'tiktok';
    case Messenger = 'messenger';
    case WhatsApp = 'whatsapp';
    case Viber = 'viber';

    public function label(): string
    {
        return match ($this) {
            self::Ota => 'OTA',
            self::TikTok => 'TikTok',
            self::WhatsApp => 'WhatsApp',
            default => ucfirst(str_replace('_', ' ', $this->value)),
        };
    }

    public function availableFor(Branch $branch): bool
    {
        $url = match ($this) {
            self::Facebook => $branch->facebook_url,
            self::Instagram => $branch->instagram_url,
            self::TikTok => $branch->tiktok_url,
            self::Messenger => $branch->messenger_url,
            self::WhatsApp => $branch->whatsapp_url,
            self::Viber => $branch->viber_url,
            default => null,
        };

        return match ($this) {
            self::Facebook, self::Instagram, self::TikTok, self::Messenger, self::WhatsApp, self::Viber => filled($url),
            default => true,
        };
    }
}
