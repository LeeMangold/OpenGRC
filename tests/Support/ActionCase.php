<?php

namespace Tests\Support;

use App\Models\User;
use Closure;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\Model;

/**
 * One Filament action, described once and then run twice: as somebody who can open the page but
 * lacks the ability, and as the same person with only that ability added.
 */
class ActionCase
{
    /**
     * @param  class-string  $component
     * @param  string|TestAction|array<int, string|TestAction>  $action
     * @param  array<string>|Closure(User): void  $grant  what turns the refused user into a permitted one
     * @param  Closure(User): void  $succeeded  asserts what the permitted call did
     * @param  array<string, mixed>  $parameters
     * @param  array<string, mixed>  $data
     * @param  array<int, Model>|null  $selected
     * @param  array<string>  $access  permissions both users need to reach the page
     */
    public function __construct(
        public string $component,
        public string|TestAction|array $action,
        public array|Closure $grant,
        public Closure $succeeded,
        public array $parameters = [],
        public array $data = [],
        public ?array $selected = null,
        public array $access = [],
        public string $panel = 'app',
    ) {}
}
