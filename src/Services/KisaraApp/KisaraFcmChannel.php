<?php

namespace Nawasara\AsnPortal\Services\KisaraApp;

use Nawasara\Notification\Channels\FcmChannel;

/**
 * FCM channel of the Kisara mobile app: its own Firebase project
 * (kisara-asn-ponorogo, T-42) with the service account in Vault group
 * `fcm-kisara`. Hub warga keeps `fcm`. No fallback to `fcm`: a token of the
 * Kisara project sent with Hub's key is refused as SENDER_ID_MISMATCH and
 * would be deleted as dead. Also the Vault "test" handler of that group.
 */
class KisaraFcmChannel extends FcmChannel
{
    public const VAULT_GROUP = 'fcm-kisara';

    public function vaultGroup(): string
    {
        return self::VAULT_GROUP;
    }
}
