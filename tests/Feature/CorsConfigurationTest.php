<?php

namespace Tests\Feature;

use Tests\TestCase;

class CorsConfigurationTest extends TestCase
{
    public function test_preflight_allows_pwa_and_web_production_origins(): void
    {
        $origins = [
            'https://pwa-kt.nexora-technology.id',
            'https://kaoemtelapak.nexora-technology.id',
            'https://bisque-grasshopper-732887.hostingersite.com',
            'http://localhost:5173',
        ];

        foreach ($origins as $origin) {
            $response = $this->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'POST',
                'Access-Control-Request-Headers' => 'Content-Type, Authorization, X-Client-Platform, X-Fiscal-Year-Id',
            ])->options('/api/login');

            $response->assertStatus(204);
            $this->assertSame($origin, $response->headers->get('Access-Control-Allow-Origin'));
            $this->assertSame('true', $response->headers->get('Access-Control-Allow-Credentials'));
        }
    }

    public function test_preflight_rejects_untrusted_origin_header(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'https://untrusted.example.com',
            'Access-Control-Request-Method' => 'POST',
        ])->options('/api/login');

        $this->assertNull($response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_public_htaccess_dynamically_reflects_both_frontend_origins(): void
    {
        $htaccess = file_get_contents(public_path('.htaccess'));

        $this->assertIsString($htaccess);
        $this->assertStringContainsString('SetEnvIf Origin "^https://kaoemtelapak\.nexora-technology\.id$" CORS_ORIGIN=$0', $htaccess);
        $this->assertStringContainsString('SetEnvIf Origin "^https://pwa-kt\.nexora-technology\.id$" CORS_ORIGIN=$0', $htaccess);
        $this->assertStringContainsString('Header always set Access-Control-Allow-Origin "%{CORS_ORIGIN}e" env=CORS_ORIGIN', $htaccess);
    }
}
