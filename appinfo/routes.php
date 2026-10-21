<?php
return [
    'routes' => [
        ['name' => 'admin#list', 'url' => '/api/list', 'verb' => 'GET'],
        ['name' => 'admin#protect', 'url' => '/api/protect', 'verb' => 'POST'],
        ['name' => 'admin#unprotect', 'url' => '/api/unprotect', 'verb' => 'POST'],
        ['name' => 'admin#check', 'url' => '/api/check', 'verb' => 'GET'],
        ['name' => 'admin#clearCache', 'url' => '/api/cache/clear', 'verb' => 'POST'],
        ['name' => 'admin#getFolderStatuses', 'url' => '/api/status', 'verb' => 'GET'],
        ['name' => 'admin#checkExists', 'url' => '/api/exists', 'verb' => 'GET'],
        ['name' => 'admin#listGroupFolders', 'url' => '/api/groupfolders', 'verb' => 'GET'],
        ['name' => 'admin#updateReason', 'url' => '/api/update-reason', 'verb' => 'POST'],
        ['name' => 'admin#browse', 'url' => '/api/browse', 'verb' => 'GET'],
        ['name' => 'admin#saveDisplaySettings', 'url' => '/api/settings/display', 'verb' => 'POST'],
        ['name' => 'widget#getData', 'url' => '/api/widget/data', 'verb' => 'GET'],
        ['name' => 'guard#index', 'url' => '/api/guard', 'verb' => 'GET'],
        ['name' => 'guard#saveSettings', 'url' => '/api/guard/settings', 'verb' => 'POST'],
    ],
    'ocs' => [
        // Actions of the mass deletion guard's notifications: OCS so that the desktop
        // client recognises the reply as a success (see GuardApiController).
        ['name' => 'guardApi#release', 'url' => '/api/v1/guard/{id}/release', 'verb' => 'POST'],
        ['name' => 'guardApi#restore', 'url' => '/api/v1/guard/{id}/restore', 'verb' => 'POST'],
    ],
];
