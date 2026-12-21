<?php

declare(strict_types=1);

return [
	'routes' => [
		['name' => 'meeting#index', 'url' => '/api/v1/meetings', 'verb' => 'GET'],
		['name' => 'meeting#create', 'url' => '/api/v1/meetings', 'verb' => 'POST'],
		['name' => 'meeting#show', 'url' => '/api/v1/meetings/{id}', 'verb' => 'GET'],
		['name' => 'meeting#finalize', 'url' => '/api/v1/meetings/{id}/finalize', 'verb' => 'POST'],
		['name' => 'agenda_item#create', 'url' => '/api/v1/meetings/{id}/agenda-items', 'verb' => 'POST'],
		['name' => 'agenda_item#update', 'url' => '/api/v1/agenda-items/{id}', 'verb' => 'PUT'],
		['name' => 'agenda_item#destroy', 'url' => '/api/v1/agenda-items/{id}', 'verb' => 'DELETE'],
	],
];
