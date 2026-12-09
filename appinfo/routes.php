<?php
declare(strict_types=1);

return [
    'routes' => [
        ['name' => 'page#index', 'url' => '/', 'verb' => 'GET'],
        ['name' => 'page#print', 'url' => '/print', 'verb' => 'GET'],
        ['name' => 'page#app', 'url' => '/app', 'verb' => 'GET'],
        ['name' => 'page#manifest', 'url' => '/manifest.webmanifest', 'verb' => 'GET'],
        ['name' => 'page#sw', 'url' => '/sw.js', 'verb' => 'GET'],
        ['name' => 'page#icon', 'url' => '/icon/{kind}/{size}.png', 'verb' => 'GET'],

        ['name' => 'api#bundle', 'url' => '/api/bundle', 'verb' => 'GET'],
        ['name' => 'api#state', 'url' => '/api/state', 'verb' => 'GET'],
        ['name' => 'api#saveSettings', 'url' => '/api/settings', 'verb' => 'POST'],
        ['name' => 'api#saveSharedCalendar', 'url' => '/api/sharedcalendar', 'verb' => 'POST'],
        ['name' => 'api#saveCalImport', 'url' => '/api/calimport', 'verb' => 'POST'],

        ['name' => 'api#saveService', 'url' => '/api/services', 'verb' => 'POST'],
        ['name' => 'api#deleteService', 'url' => '/api/services/{id}', 'verb' => 'DELETE'],
        ['name' => 'api#saveMember', 'url' => '/api/members', 'verb' => 'POST'],
        ['name' => 'api#removeMember', 'url' => '/api/members/remove', 'verb' => 'POST'],
        ['name' => 'api#saveMemberRhythm', 'url' => '/api/members/rhythm', 'verb' => 'POST'],
        ['name' => 'api#saveTurnus', 'url' => '/api/members/turnus', 'verb' => 'POST'],
        ['name' => 'api#addPair', 'url' => '/api/pairs', 'verb' => 'POST'],
        ['name' => 'api#deletePair', 'url' => '/api/pairs/{id}', 'verb' => 'DELETE'],
        ['name' => 'api#users', 'url' => '/api/users', 'verb' => 'GET'],
        ['name' => 'api#savePerson', 'url' => '/api/persons', 'verb' => 'POST'],

        ['name' => 'api#saveSeries', 'url' => '/api/series', 'verb' => 'POST'],
        ['name' => 'api#deleteSeries', 'url' => '/api/series/{id}', 'verb' => 'DELETE'],

        ['name' => 'api#events', 'url' => '/api/events', 'verb' => 'GET'],
        ['name' => 'api#saveEvent', 'url' => '/api/events', 'verb' => 'POST'],
        ['name' => 'api#deleteEvent', 'url' => '/api/events/{id}', 'verb' => 'DELETE'],
        ['name' => 'api#assign', 'url' => '/api/assign', 'verb' => 'POST'],
        ['name' => 'api#swapSlots', 'url' => '/api/assign/swap', 'verb' => 'POST'],
        ['name' => 'api#candidates', 'url' => '/api/candidates', 'verb' => 'GET'],

        ['name' => 'api#absences', 'url' => '/api/absences', 'verb' => 'GET'],
        ['name' => 'api#saveAbsence', 'url' => '/api/absences', 'verb' => 'POST'],
        ['name' => 'api#deleteAbsence', 'url' => '/api/absences/{id}', 'verb' => 'DELETE'],

        ['name' => 'api#propose', 'url' => '/api/plan/propose', 'verb' => 'POST'],
        ['name' => 'api#publish', 'url' => '/api/plan/publish', 'verb' => 'POST'],
        ['name' => 'api#myCalendar', 'url' => '/api/mycalendar', 'verb' => 'GET'],
        ['name' => 'api#saveMyCalendar', 'url' => '/api/mycalendar', 'verb' => 'POST'],
        ['name' => 'api#swaps', 'url' => '/api/swaps', 'verb' => 'GET'],
        ['name' => 'api#swapOptions', 'url' => '/api/swaps/options', 'verb' => 'GET'],
        ['name' => 'api#requestSwap', 'url' => '/api/swaps', 'verb' => 'POST'],
        ['name' => 'api#answerSwap', 'url' => '/api/swaps/{id}/answer', 'verb' => 'POST'],
        ['name' => 'api#takeSwap', 'url' => '/api/swaps/{id}/take', 'verb' => 'POST'],
        ['name' => 'api#cancelSwap', 'url' => '/api/swaps/{id}/cancel', 'verb' => 'POST'],
        ['name' => 'api#myNotify', 'url' => '/api/mynotify', 'verb' => 'GET'],
        ['name' => 'api#saveMyNotify', 'url' => '/api/mynotify', 'verb' => 'POST'],
        ['name' => 'api#testNotify', 'url' => '/api/notify/test', 'verb' => 'POST'],
        ['name' => 'api#testSms', 'url' => '/api/sms/test', 'verb' => 'POST'],
        ['name' => 'api#saveSms', 'url' => '/api/sms', 'verb' => 'POST'],
        ['name' => 'api#holidays', 'url' => '/api/holidays', 'verb' => 'GET'],
        ['name' => 'api#saveHolidays', 'url' => '/api/holidays', 'verb' => 'POST'],
        ['name' => 'api#refreshHolidays', 'url' => '/api/holidays/refresh', 'verb' => 'POST'],
        ['name' => 'api#stats', 'url' => '/api/stats', 'verb' => 'GET'],
    ],
];
