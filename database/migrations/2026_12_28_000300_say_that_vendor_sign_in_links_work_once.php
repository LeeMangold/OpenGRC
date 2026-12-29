<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Admins can edit these mail templates, so only a body that is still exactly the
 * shipped one gets the new sentence.
 */
return new class extends Migration
{
    private const array BODIES = [
        'mail.templates.vendor_invitation_body' => [
            '<p>Hello {{ $name }},</p><p>You have been invited to access the Vendor Portal for {{ $vendorName }}.</p><p>Click the link below to set up your account:</p><p><a href="{{ $magicLinkUrl }}">Access Vendor Portal</a></p><p>This link will expire in 24 hours.</p>',
            '<p>Hello {{ $name }},</p><p>You have been invited to access the Vendor Portal for {{ $vendorName }}.</p><p>Click the link below to set up your account:</p><p><a href="{{ $magicLinkUrl }}">Access Vendor Portal</a></p><p>This link works once and expires in {{ $linkExpiryHours }} hours.</p>',
        ],
        'mail.templates.vendor_magic_link_body' => [
            '<p>Hello {{ $name }},</p><p>Click the link below to access the Vendor Portal:</p><p><a href="{{ $magicLinkUrl }}">Login to Vendor Portal</a></p><p>This link will expire at {{ $expiresAt }}.</p>',
            '<p>Hello {{ $name }},</p><p>Click the link below to access the Vendor Portal:</p><p><a href="{{ $magicLinkUrl }}">Login to Vendor Portal</a></p><p>This link works once and expires at {{ $expiresAt }}.</p>',
        ],
    ];

    public function up(): void
    {
        foreach (self::BODIES as $key => [$old, $new]) {
            $this->replace($key, $old, $new);
        }
    }

    public function down(): void
    {
        foreach (self::BODIES as $key => [$old, $new]) {
            $this->replace($key, $new, $old);
        }
    }

    private function replace(string $key, string $from, string $to): void
    {
        $setting = DB::table('settings')->where('key', $key)->first();

        if ($setting !== null && json_decode((string) $setting->value) === $from) {
            DB::table('settings')->where('key', $key)->update(['value' => json_encode($to)]);
        }
    }
};
