<?php

// Separate PHP process for a real concurrent checkout, strictly on the test DB.
putenv('APP_ENV=testing');
putenv('DB_DATABASE=hgh_restaurant_test');
require __DIR__ . '/../../vendor/autoload.php';
$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
if (($input['connection']['database'] ?? '') !== 'hgh_restaurant_test') exit(2);
$app = require __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'pgsql', 'database.connections.pgsql' => $input['connection'],
    'cache.default' => 'array', 'session.driver' => 'array', 'mail.default' => 'array']);
Illuminate\Support\Facades\DB::purge('pgsql');
if (Illuminate\Support\Facades\DB::selectOne('SELECT current_database() AS name')->name !== 'hgh_restaurant_test') exit(3);
Illuminate\Support\Facades\DB::selectOne("SELECT set_config('application_name', ?, false)", [$input['name']]);
Laravel\Sanctum\Sanctum::actingAs(App\Models\User::findOrFail($input['user_id']));
$request = Illuminate\Http\Request::create('/api/bills', 'POST', server: [
    'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ACCEPT_LANGUAGE' => 'en',
], content: json_encode($input['payload']));
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$response = $kernel->handle($request);
echo json_encode(['status' => $response->getStatusCode(), 'body' => json_decode($response->getContent(), true)]);
$kernel->terminate($request, $response);
