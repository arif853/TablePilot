<?php

use App\Models\ContactEnquiry;
use App\Models\User;

test('super admin can find an exact enquiry name', function () {
    $admin = User::factory()->superAdmin()->create();

    ContactEnquiry::create([
        'name' => 'QA Enquiry 20261028-1411-retest-728',
        'email' => 'qa-enquiry-728@example.com',
        'message' => 'Test enquiry for exact name search.',
        'status' => 'new',
    ]);

    ContactEnquiry::create([
        'name' => 'Another Customer',
        'email' => 'another@example.com',
        'message' => 'This record should not match.',
        'status' => 'new',
    ]);

    $response = $this->withHeaders(bearer($admin))->getJson(
        '/api/admin/enquiries?page=1&per_page=20&status=&search='
        . urlencode('QA Enquiry 20261028-1411-retest-728')
    );

    $response->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'QA Enquiry 20261028-1411-retest-728');
});
