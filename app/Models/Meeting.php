<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Meeting extends Model
{
    /** Lowercase letters and digits without look-alikes (0/o, 1/l/i), so codes can be read aloud and typed. */
    public const CODE_ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    public const CODE_LENGTH = 7;

    protected $guarded = ['id'];

    /**
     * 31^7 ≈ 2.75e10 codes. Lookups are rate limited and non-open meetings still need host approval.
     * Meetings created before short codes keep their 32-character hex codes, which still resolve.
     */
    public static function generateCode(): string
    {
        do {
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::CODE_ALPHABET[random_int(0, strlen(self::CODE_ALPHABET) - 1)];
            }
        } while (self::where('meeting_code', $code)->exists());

        return $code;
    }

    protected $hidden = ['id'];

    protected function casts(): array
    {
        return ['started_at' => 'datetime', 'ended_at' => 'datetime', 'expires_at' => 'datetime', 'locked' => 'boolean', 'scheduled_at' => 'datetime'];
    }

    public function getRouteKeyName(): string
    {
        return 'meeting_code';
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(MeetingBooking::class);
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(MeetingParticipant::class);
    }

    public function admissions(): HasMany
    {
        return $this->hasMany(MeetingAdmission::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(MeetingEvent::class);
    }
}
