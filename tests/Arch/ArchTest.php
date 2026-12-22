<?php

arch('core stays UI-agnostic')
    ->expect('Eloysium\Inventory')
    ->not->toUse(['Filament', 'Inertia', 'Livewire', 'Illuminate\View', 'Illuminate\Http\Request']);

arch('actions do not depend on the HTTP request or the auth guard')
    ->expect('Eloysium\Inventory\Actions')
    ->not->toUse(['auth', 'request', 'session', 'Illuminate\Support\Facades\Auth', 'Illuminate\Support\Facades\Request']);

arch('actions are final')
    ->expect('Eloysium\Inventory\Actions')
    ->toBeFinal();

arch('enums are string backed')
    ->expect('Eloysium\Inventory\Enums')
    ->toBeStringBackedEnums();

arch('exceptions extend the domain base exception')
    ->expect('Eloysium\Inventory\Exceptions')
    ->toExtend('Eloysium\Inventory\Exceptions\InventoryException')
    ->ignoring('Eloysium\Inventory\Exceptions\InventoryException');

arch('models extend the prefixed base model')
    ->expect('Eloysium\Inventory\Models')
    ->toExtend('Eloysium\Inventory\Models\InventoryModel')
    ->ignoring('Eloysium\Inventory\Models\InventoryModel');

arch('DTOs are readonly')
    ->expect('Eloysium\Inventory\Data')
    ->toBeReadonly();

arch('no debugging leftovers')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'die', 'print_r'])
    ->not->toBeUsed();
