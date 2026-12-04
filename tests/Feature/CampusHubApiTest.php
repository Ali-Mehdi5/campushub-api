<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CampusHubApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_and_login(): void
    {
        $response = $this->postJson('/api/register', [
            'name' => 'Admin User',
            'email' => 'admin@campushub.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
            'role' => 'admin',
        ]);

        $response->assertStatus(201)
                 ->assertJsonStructure(['user', 'token']);

        $loginResponse = $this->postJson('/api/login', [
            'email' => 'admin@campushub.com',
            'password' => 'password123',
        ]);

        $loginResponse->assertStatus(200)
                      ->assertJsonStructure(['token']);
    }

    public function test_only_admin_can_create_department(): void
    {
        $student = User::factory()->create(['role' => 'student']);
        $admin = User::factory()->create(['role' => 'admin']);

        // Student should get 403 Forbidden
        $this->actingAs($student, 'sanctum')
             ->postJson('/api/departments', ['name' => 'Computer Science', 'code' => 'BSCS'])
             ->assertStatus(403);

        // Admin should get 201 Created
        $this->actingAs($admin, 'sanctum')
             ->postJson('/api/departments', ['name' => 'Computer Science', 'code' => 'BSCS'])
             ->assertStatus(201);
    }
}