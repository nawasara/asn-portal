<?php

namespace Nawasara\AsnPortal\Livewire\KisaraApp\Section;

use Livewire\Attributes\Computed;
use Livewire\Component;
use Nawasara\AsnPortal\Services\KisaraApp\AppSettings;
use Nawasara\AsnPortal\Support\KisaraAppSettingsRules as Rules;
use Nawasara\AuthPrimitives\Traits\WithSudo;

/**
 * Version gate and support link of the Kisara mobile app (FR-20).
 *
 * Shows the effective value and where it comes from (database or env). A
 * save needs a reason, is audited by AppSettings::save, and raising the
 * minimum asks for sudo: it blocks every phone below that version.
 */
class Settings extends Component
{
    use WithSudo;

    public string $minVersionCode = '0';

    public string $recommendedVersionCode = '0';

    public string $supportUrl = '';

    public string $reason = '';

    public function mount(): void
    {
        $this->authorize('kisara-app.manage');
        $this->loadCurrent();
    }

    #[Computed]
    public function current(): array
    {
        return app(AppSettings::class)->all();
    }

    /** True while the typed minimum is higher than the live one: show the warning. */
    #[Computed]
    public function raisingMinimum(): bool
    {
        $typed = Rules::parseVersion($this->minVersionCode);

        return $typed !== null && Rules::raisesMinimum((int) $this->current[Rules::MIN_VERSION]['value'], $typed);
    }

    public function save(): void
    {
        $this->authorize('kisara-app.manage');

        $input = $this->input();
        $errors = Rules::validate($input, $this->reason);
        if ($errors !== []) {
            $this->resetErrorBag();
            foreach ($errors as $field => $message) {
                $this->addError($this->property($field), $message);
            }

            return;
        }

        if ($this->raisingMinimum && ! $this->requireSudo('menaikkan versi minimum aplikasi Kisara')) {
            return;
        }

        $changes = app(AppSettings::class)->save($input, $this->reason, auth()->id());

        unset($this->current, $this->raisingMinimum);
        $this->resetErrorBag();
        $this->reason = '';
        $this->loadCurrent();

        $this->dispatch('toast', ['type' => $changes === [] ? 'info' : 'success', 'message' => $changes === []
            ? 'Tidak ada perubahan.'
            : 'Pengaturan aplikasi Kisara disimpan. Aplikasi memakainya dalam sekitar 1 menit.']);
    }

    public function render()
    {
        return view('nawasara-asn-portal::livewire.pages.kisara-app.section.settings');
    }

    /** @return array<string, string> */
    private function input(): array
    {
        return [
            Rules::MIN_VERSION => trim($this->minVersionCode),
            Rules::RECOMMENDED_VERSION => trim($this->recommendedVersionCode),
            Rules::SUPPORT_URL => trim($this->supportUrl),
        ];
    }

    private function property(string $field): string
    {
        return match ($field) {
            Rules::MIN_VERSION => 'minVersionCode',
            Rules::RECOMMENDED_VERSION => 'recommendedVersionCode',
            Rules::SUPPORT_URL => 'supportUrl',
            default => $field,
        };
    }

    private function loadCurrent(): void
    {
        $current = app(AppSettings::class)->all();
        $this->minVersionCode = (string) $current[Rules::MIN_VERSION]['value'];
        $this->recommendedVersionCode = (string) $current[Rules::RECOMMENDED_VERSION]['value'];
        $this->supportUrl = (string) $current[Rules::SUPPORT_URL]['value'];
    }
}
