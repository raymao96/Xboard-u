<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Setting as SettingModel;
use App\Support\Setting;
use Illuminate\Support\Facades\Cache;
use stdClass;
use Throwable;

final class AdminAppearanceService
{
    private const KEY = 'admin_appearance';
    private const EMPTY_LIBRARY = ['active' => 'default', 'themes' => []];
    private const MAX_BYTES = 32768;
    private const COLORS = [
        'background', 'foreground', 'card', 'card-foreground', 'popover', 'popover-foreground',
        'primary', 'primary-foreground', 'secondary', 'secondary-foreground', 'muted', 'muted-foreground',
        'accent', 'accent-foreground', 'destructive', 'destructive-foreground', 'border', 'input', 'input-bg',
        'ring', 'sidebar', 'sidebar-foreground', 'sidebar-border', 'sidebar-accent', 'sidebar-accent-foreground',
        'xb-surface', 'xb-heading', 'xb-panel', 'xb-raised', 'xb-accent-soft', 'xb-border-accent', 'xb-accent', 'xb-scrollbar',
    ];
    private const SWATCHES = ['primary', 'background', 'sidebar', 'card'];
    private const META = ['id', 'name', 'version', 'author', 'description'];
    private const FONTS = [
        'system' => null, 'sans' => 'sans-serif', 'serif' => 'serif', 'mono' => 'monospace',
    ];
    private const SHADOWS = [
        'default' => null, 'none' => 'none', 'soft' => '0 2px 8px rgb(0 0 0 / 0.08)',
        'medium' => '0 4px 14px rgb(0 0 0 / 0.16)',
    ];

    public function currentCss(): string
    {
        try {
            $library = $this->library();
            $active = $library['active'] ?? null;
            if (is_string($active) && $active !== 'default') {
                return $this->css($this->theme($library['themes'][$active] ?? null, $active));
            }
        } catch (ApiException) {
            // The login page remains usable. Only the authenticated list reports corruption.
        }
        return '';
    }

    public function listing(): array
    {
        $library = $this->library();
        $cards = [['id' => 'default']];
        $invalid = [];
        foreach ($library['themes'] as $id => $value) {
            try {
                $theme = $this->theme($value, (string) $id);
            } catch (ApiException) {
                $invalid[] = (string) $id;
                continue;
            }
            $card = array_intersect_key($theme, array_flip(self::META));
            foreach (['light', 'dark'] as $mode) {
                $card[$mode] = (object) array_intersect_key($theme[$mode] ?? [], array_flip(self::SWATCHES));
            }
            $cards[] = $card;
        }
        $active = $library['active'] ?? null;
        return [
            'active' => in_array($active, array_column($cards, 'id'), true) ? $active : null,
            'themes' => $cards,
            'invalid' => $invalid,
        ];
    }

    public function upload(string $json): void
    {
        $input = json_decode($json);
        if (!$input instanceof stdClass) {
            throw new ApiException(__('appearance.file'), 422);
        }
        $fields = (array) $input;
        foreach (['light', 'dark', 'appearance'] as $section) {
            if (!array_key_exists($section, $fields)) {
                continue;
            }
            if (!$fields[$section] instanceof stdClass) {
                $this->invalid($section);
            }
            $fields[$section] = (array) $fields[$section];
            if (!$fields[$section]) {
                unset($fields[$section]);
            }
        }
        $theme = $this->theme($fields);
        $this->change('upload', $theme['id'], $theme);
    }

    public function activate(string $id): array
    {
        $theme = $this->change('activate', $id);
        return ['active' => $id, 'css' => $theme === null ? '' : $this->css($theme)];
    }

    public function delete(string $id): void
    {
        $this->change('delete', $id);
    }

    private function invalid(string $field): never
    {
        throw new ApiException(__('appearance.invalid', ['field' => $field]), 422);
    }

    private function theme(mixed $theme, ?string $expectedId = null): array
    {
        if (!is_array($theme) || ($theme['schema'] ?? null) !== 1) {
            $this->invalid('schema');
        }
        $unknown = array_diff(array_keys($theme), self::META, ['schema', 'light', 'dark', 'appearance']);
        if ($unknown) {
            $this->invalid((string) reset($unknown));
        }
        $id = $theme['id'] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-z0-9_-]+\z/', $id) || $id === 'default'
            || ($expectedId !== null && $id !== $expectedId)) {
            $this->invalid('id');
        }
        if (!is_string($theme['name'] ?? null) || trim($theme['name']) === '' || mb_strlen($theme['name']) > 80) {
            $this->invalid('name');
        }
        foreach (['version', 'author', 'description'] as $field) {
            if (array_key_exists($field, $theme) && !is_string($theme[$field])) {
                $this->invalid($field);
            }
        }
        foreach (['light', 'dark', 'appearance'] as $section) {
            if (array_key_exists($section, $theme) && !is_array($theme[$section])) {
                $this->invalid($section);
            }
        }
        foreach (['light', 'dark'] as $mode) {
            foreach ($theme[$mode] ?? [] as $name => $color) {
                if (!in_array($name, self::COLORS, true) || !is_string($color) || !preg_match('/\A#[a-fA-F0-9]{6}\z/', $color)) {
                    $this->invalid("$mode.$name");
                }
            }
        }
        foreach ($theme['appearance'] ?? [] as $key => $value) {
            $valid = match ($key) {
                'radius' => (is_int($value) || is_float($value)) && $value >= 4 && $value <= 16,
                'font' => is_string($value) && array_key_exists($value, self::FONTS),
                'shadow' => is_string($value) && array_key_exists($value, self::SHADOWS),
                default => false,
            };
            if (!$valid) {
                $this->invalid("appearance.$key");
            }
        }
        if (empty($theme['light']) && empty($theme['dark']) && empty($theme['appearance'])) {
            throw new ApiException(__('appearance.empty'), 422);
        }
        return $theme;
    }

    private function library(bool $fresh = false): array
    {
        if ($fresh) {
            // A request may already hold a settings snapshot from before it acquired the lock.
            $row = SettingModel::query()->useWritePdo()->toBase()->where('name', self::KEY)->first(['value']);
            $library = $row === null ? self::EMPTY_LIBRARY : json_decode((string) $row->value, true);
        } else {
            $library = app(Setting::class)->get(self::KEY, self::EMPTY_LIBRARY);
        }
        if (!is_array($library) || !is_array($library['themes'] ?? null)
            || array_diff_key($library, self::EMPTY_LIBRARY)) {
            throw new ApiException(__('appearance.corrupt'), 409);
        }
        return $library;
    }

    private function change(string $action, string $id, ?array $uploaded = null): ?array
    {
        try {
            $lock = Cache::store('redis')->lock('admin_appearance:write', 10);
            $lock->block(2);
        } catch (Throwable) {
            throw new ApiException(__('appearance.busy'), 423);
        }

        try {
            $library = $this->library(true);
            $selected = null;
            if ($action === 'upload') {
                if (array_key_exists($id, $library['themes'])) {
                    throw new ApiException(__('appearance.duplicate'), 409);
                }
                if (count($library['themes']) >= 10) {
                    throw new ApiException(__('appearance.limit'), 422);
                }
                $library['themes'][$id] = $uploaded;
            } elseif ($action === 'activate') {
                if ($id !== 'default') {
                    $selected = $this->theme($library['themes'][$id] ?? throw new ApiException(__('appearance.missing'), 409), $id);
                }
                $library['active'] = $id;
            } else {
                if ($id === 'default' || ($library['active'] ?? null) === $id) {
                    throw new ApiException(__('appearance.protected'), 409);
                }
                if (!array_key_exists($id, $library['themes'])) {
                    throw new ApiException(__('appearance.missing'), 409);
                }
                unset($library['themes'][$id]);
            }

            // Encode the collection as a map even for an empty or numeric-only set of IDs.
            $library['themes'] = (object) $library['themes'];
            $this->checkSize($library);
            if ($action === 'upload') {
                $longest = 'default';
                foreach ($library['themes'] as $key => $value) {
                    if (strlen($key) <= strlen($longest)) {
                        continue;
                    }
                    try {
                        $longest = $this->theme($value, $key)['id'];
                    } catch (ApiException) {
                        // Keep an unrelated invalid entry intact, but it cannot be activated.
                    }
                }
                $this->checkSize(['active' => $longest] + $library);
            }
            admin_setting([self::KEY => $library]);
            return $selected;
        } finally {
            $lock->release();
        }
    }

    private function checkSize(array $library): void
    {
        $encoded = json_encode($library);
        if ($encoded === false || strlen($encoded) > self::MAX_BYTES) {
            throw new ApiException(__('appearance.capacity'), 422);
        }
    }

    // Accept only a validated theme. No metadata or uploaded CSS enters the stylesheet.
    private function css(array $theme): string
    {
        $css = '';
        foreach (['light' => ':root:not(.dark)', 'dark' => ':root.dark'] as $mode => $selector) {
            if (empty($theme[$mode])) {
                continue;
            }
            $css .= $selector . '{';
            foreach ($theme[$mode] as $name => $color) {
                $css .= "--$name:$color;";
            }
            $css .= '}';
        }
        $appearance = $theme['appearance'] ?? [];
        $common = '';
        if (isset($appearance['radius'])) {
            $common .= '--radius:' . $appearance['radius'] . 'px;';
        }
        if ($font = self::FONTS[$appearance['font'] ?? 'system']) {
            $common .= "--admin-font:$font;";
        }
        if ($shadow = self::SHADOWS[$appearance['shadow'] ?? 'default']) {
            $common .= "--admin-card-shadow:$shadow;";
        }
        return $css . ($common === '' ? '' : ':root{' . $common . '}');
    }
}
