<?php

namespace Nawasara\AsnPortal\Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        $permissions = [
            // Panel pages that manage the portal's public content: app
            // catalog, help items, legal documents.
            'asn-portal.content.view',
            'asn-portal.content.manage',

            // Publishing a legal document is split from editing drafts: a
            // published version binds every civil servant and cannot be
            // changed afterwards.
            'asn-portal.legal.publish',

            // Weekly mailbox openings per channel (Roundcube vs Kisara Mail).
            'asn-portal.usage.view',

            // Akses Layanan Kisara: who may use which Kisara app during the
            // pilot. manage = add, change, deactivate, delete (sudo), and the
            // per-app kill switch / open-to-all.
            'asn-portal.access.view',
            'asn-portal.access.manage',

            // Aplikasi Kisara: minimum/recommended version, support link and
            // the usage summary of the mobile app. One permission: the page
            // is small and its only action changes what every phone may run.
            'kisara-app.manage',

            // Cek TTE (FR-38): verify a PDF and check the TTE account status
            // of ANY person by NIK or email. Each status check is audited.
            'asn-portal.tte.check',
        ];

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::where('name', 'developer')->first();

        if ($role) {
            $role->givePermissionTo($permissions);
        }
    }
}
