<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Notice extends Model
{
    public const TAG_TW = 'TW';
    public const TAG_CN = 'CN';
    public const TAG_MISMATCH = 'MISMATCH';
    public const TAG_PIN = 'pin';
    public const TAG_POPUP = 'popup';

    public const AUDIENCE_ALL = 'all';
    public const AUDIENCE_TW = 'tw';
    public const AUDIENCE_CN = 'cn';
    public const AUDIENCE_MISMATCH = 'mismatch';

    private const CONTROL_TAGS = [
        'tw',
        'cn',
        'mismatch',
        'pin',
        'popup',
    ];

    protected $table = 'v2_notice';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'tags' => 'array',
        'show' => 'boolean',
    ];

    /**
     * @return array<int, string>
     */
    public function normalizedTags(): array
    {
        $raw = is_array($this->tags) ? $this->tags : [];
        $result = [];
        foreach ($raw as $tag) {
            if (!is_string($tag)) {
                continue;
            }
            $trimmed = trim($tag);
            if ($trimmed !== '') {
                $result[] = $trimmed;
            }
        }
        return $result;
    }

    public function hasControlTag(string $tag): bool
    {
        $target = strtolower(trim($tag));
        foreach ($this->normalizedTags() as $item) {
            if (strtolower($item) === $target) {
                return true;
            }
        }
        return false;
    }

    public function getAudience(): string
    {
        if ($this->hasControlTag(self::TAG_MISMATCH)) {
            return self::AUDIENCE_MISMATCH;
        }

        $hasTw = $this->hasControlTag(self::TAG_TW);
        $hasCn = $this->hasControlTag(self::TAG_CN);

        if ($hasTw && !$hasCn) {
            return self::AUDIENCE_TW;
        }
        if ($hasCn && !$hasTw) {
            return self::AUDIENCE_CN;
        }
        return self::AUDIENCE_ALL;
    }

    public function isVisibleForRegion(bool $isTW): bool
    {
        return $this->isVisibleForContext($isTW, $isTW);
    }

    public function isVisibleForContext(bool $userIsTW, bool $hostIsTW): bool
    {
        $audience = $this->getAudience();
        if ($userIsTW !== $hostIsTW) {
            return $audience === self::AUDIENCE_MISMATCH;
        }
        if ($audience === self::AUDIENCE_MISMATCH) {
            return false;
        }
        if ($audience === self::AUDIENCE_ALL) {
            return true;
        }
        return $audience === ($userIsTW ? self::AUDIENCE_TW : self::AUDIENCE_CN);
    }

    public function isPinned(): bool
    {
        return $this->hasControlTag(self::TAG_PIN);
    }

    public function isPopup(): bool
    {
        return $this->hasControlTag(self::TAG_POPUP);
    }

    /**
     * @return array<int, string>
     */
    public function getDisplayTags(): array
    {
        return array_values(array_filter(
            $this->normalizedTags(),
            static fn (string $tag): bool => !in_array(strtolower($tag), self::CONTROL_TAGS, true)
        ));
    }
}
