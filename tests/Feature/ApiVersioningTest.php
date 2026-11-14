<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Routes publiées sous /api/v1. L'alias /api est temporaire (le temps que l'app change ses adresses)
 * et doit être supprimé avant la publication : ce test devra alors être adapté.
 */
class ApiVersioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_routes_sous_api_v1(): void
    {
        $this->getJson('/api/v1/ping')->assertOk()->assertJsonPath('status', 'ok');
        $this->getJson('/api/v1/competitions')->assertOk();
        $this->postJson('/api/v1/auth/login', [])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
        $this->getJson('/api/v1/nope')->assertNotFound()->assertJsonPath('code', 'not_found');
    }

    public function test_alias_temporaire_sans_version(): void
    {
        $this->getJson('/api/ping')->assertOk();
        $this->getJson('/api/competitions')->assertOk();
        $this->postJson('/api/auth/login', [])->assertStatus(422)->assertJsonPath('code', 'validation_failed');
    }
}
