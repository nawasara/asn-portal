<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\AsnPortal\Services\KisaraApp\KisaraFcmChannel;
use PHPUnit\Framework\TestCase;

/**
 * Kisara mobile push goes through its own Firebase project (T-42), never the
 * Hub warga project.
 */
class KisaraFcmChannelLogicTest extends TestCase
{
    public function test_kisara_channel_reads_its_own_vault_group(): void
    {
        $this->assertSame('fcm-kisara', (new KisaraFcmChannel)->vaultGroup());
        $this->assertSame('fcm', (new KisaraFcmChannel)->name(), 'channel name unchanged for payloads');
    }

    public function test_kisara_push_sender_is_bound_to_the_kisara_channel(): void
    {
        $provider = (string) file_get_contents(__DIR__.'/../src/AsnPortalServiceProvider.php');
        $this->assertStringContainsString('fn () => new Services\KisaraApp\FcmPushSender(new Services\KisaraApp\KisaraFcmChannel)', $provider);
    }
}
