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
		['name' => 'meeting#start', 'url' => '/api/v1/meetings/{id}/start', 'verb' => 'POST'],
		['name' => 'meeting#end', 'url' => '/api/v1/meetings/{id}/end', 'verb' => 'POST'],
		['name' => 'meeting#setMinuteTaker', 'url' => '/api/v1/meetings/{id}/minute-taker', 'verb' => 'PUT'],
		['name' => 'meeting#setLocation', 'url' => '/api/v1/meetings/{id}/location', 'verb' => 'PUT'],
		['name' => 'meeting#setChair', 'url' => '/api/v1/meetings/{id}/chair', 'verb' => 'PUT'],
		['name' => 'agenda_item#reorder', 'url' => '/api/v1/meetings/{id}/agenda-items/order', 'verb' => 'PUT'],
		['name' => 'user#chairGroup', 'url' => '/api/v1/users/chair-group', 'verb' => 'GET'],
		['name' => 'protocol_entry#create', 'url' => '/api/v1/agenda-items/{id}/protocol-entries', 'verb' => 'POST'],
		['name' => 'protocol_entry#update', 'url' => '/api/v1/protocol-entries/{id}', 'verb' => 'PUT'],
		['name' => 'protocol_entry#destroy', 'url' => '/api/v1/protocol-entries/{id}', 'verb' => 'DELETE'],
		['name' => 'participant#create', 'url' => '/api/v1/meetings/{id}/participants', 'verb' => 'POST'],
		['name' => 'audit_log#index', 'url' => '/api/v1/meetings/{id}/audit-log', 'verb' => 'GET'],
		['name' => 'meeting#approveAgenda', 'url' => '/api/v1/meetings/{id}/approve-agenda', 'verb' => 'POST'],
		['name' => 'meeting#approvePreviousProtocol', 'url' => '/api/v1/meetings/{id}/approve-previous-protocol', 'verb' => 'POST'],
		['name' => 'resolution#create', 'url' => '/api/v1/agenda-items/{id}/resolutions', 'verb' => 'POST'],
		['name' => 'resolution#index', 'url' => '/api/v1/resolutions', 'verb' => 'GET'],
		['name' => 'resolution#search', 'url' => '/api/v1/resolutions/search', 'verb' => 'GET'],
		['name' => 'resolution#show', 'url' => '/api/v1/resolutions/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'resolution#vote', 'url' => '/api/v1/resolutions/{id}/votes', 'verb' => 'PUT', 'requirements' => ['id' => '\d+']],
		['name' => 'todo#create', 'url' => '/api/v1/agenda-items/{id}/todos', 'verb' => 'POST'],
		['name' => 'todo#index', 'url' => '/api/v1/todos', 'verb' => 'GET'],
		['name' => 'todo#show', 'url' => '/api/v1/todos/{id}', 'verb' => 'GET', 'requirements' => ['id' => '\d+']],
		['name' => 'todo#update', 'url' => '/api/v1/todos/{id}', 'verb' => 'PUT', 'requirements' => ['id' => '\d+']],
		['name' => 'todo#destroy', 'url' => '/api/v1/todos/{id}', 'verb' => 'DELETE', 'requirements' => ['id' => '\d+']],
	],
];
