<?php

declare(strict_types=1);

namespace Nawasara\AsnPortal\Tests;

use Nawasara\Api\Http\Middleware\RequireClient;
use Nawasara\AsnPortal\Support\ClientList;
use PHPUnit\Framework\TestCase;

/**
 * Daftar client untuk grup /account: satu nilai lama tetap sama, daftar
 * dipisah koma diterima, kosong tetap menolak semua.
 */
class AccountClientListLogicTest extends TestCase
{
    public function test_single_legacy_value_is_unchanged(): void
    {
        $this->assertSame('asn-portal-production', ClientList::middlewareArgument('asn-portal-production'));
    }

    public function test_comma_list_is_trimmed_and_rejoined(): void
    {
        $this->assertSame('a,b', ClientList::middlewareArgument(' a , b '));
    }

    public function test_empty_entries_and_duplicates_are_dropped(): void
    {
        $this->assertSame('a,b', ClientList::middlewareArgument('a,,b, ,a,'));
    }

    public function test_blank_or_null_yields_empty_argument(): void
    {
        $this->assertSame('', ClientList::middlewareArgument(''));
        $this->assertSame('', ClientList::middlewareArgument(' , ,'));
        $this->assertSame('', ClientList::middlewareArgument(null));
        $this->assertSame([], ClientList::parse(' , '));
    }

    public function test_either_listed_client_matches_and_others_do_not(): void
    {
        $list = ClientList::parse('asn-portal-production,kisara-android');

        $this->assertTrue(RequireClient::clientMatches(['azp' => 'asn-portal-production'], $list));
        $this->assertTrue(RequireClient::clientMatches(['azp' => 'kisara-android'], $list));
        $this->assertFalse(RequireClient::clientMatches(['azp' => 'kisara-mail'], $list));
    }

    public function test_kisara_android_does_not_match_the_mail_group(): void
    {
        $mail = ClientList::parse('kisara-mail');

        $this->assertFalse(RequireClient::clientMatches(['azp' => 'kisara-android'], $mail));
    }

    public function test_empty_list_never_matches_even_an_empty_azp(): void
    {
        $this->assertFalse(RequireClient::clientMatches(['azp' => ''], ClientList::parse('')));
        $this->assertFalse(RequireClient::clientMatches(['azp' => 'kisara-android'], ClientList::parse(' , ')));
    }
}
