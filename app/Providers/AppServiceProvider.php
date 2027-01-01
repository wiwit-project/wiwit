<?php

namespace App\Providers;

use App\Livewire\Profile\CurrencySettings;
use App\Models\Category;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Knuckles\Scribe\Scribe;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    private const string SCRIBE_EXAMPLE_TRANSACTION_DATE = '2026-07-11';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        FilamentTimezone::set(config('app.timezone'));

        // Breezy profile sections are resolved by their snake_case name, like Breezy's own components.
        Livewire::component(CurrencySettings::getProfileComponentName(), CurrencySettings::class);

        RateLimiter::for('exports', function (Request $request) {
            return Limit::perMinute(10)->by($request->user()?->getKey() ?: $request->ip());
        });

        if (class_exists(Scribe::class)) {
            // Use the isolated SQLite database only while the Scribe command process is running.
            if (app()->runningInConsole() && in_array('scribe:generate', $_SERVER['argv'] ?? [], true)) {
                config([
                    'database.default' => 'sqlite',
                    'database.connections.sqlite.database' => database_path('scribe.sqlite'),
                    'scribe.database_connections_to_transact' => ['sqlite'],
                ]);
            }

            Scribe::beforeResponseCall(function (Request $request) {
                $abilities = ['view', 'create', 'update', 'delete'];

                // create temporary user and its data. This is used when scribe wants to generate docs
                // and response example. See:
                // https://scribe.knuckles.wtf/laravel/documenting/responses#response-calls
                $user = User::factory()->create();
                $token = $user->createToken('scribe_temporary', $abilities);
                $request->headers->add(['Authorization' => "Bearer {$token->plainTextToken}"]);

                $category = Category::create([
                    'user_id' => $user->id,
                    'name' => 'Food',
                    'description' => 'Everyday expenses',
                    'is_active' => true,
                ]);
                $tags = collect([
                    Tag::factory()->for($user)->create([
                        'name' => 'Langkawi 2026',
                        'description' => 'Holiday trip with family to Langkawi',
                        'color' => '#3b82f6',
                    ]),
                    Tag::factory()->for($user)->create([
                        'name' => 'Family',
                        'description' => 'Spending on family members',
                        'color' => '#22c55e',
                    ]),
                ]);

                Transaction::factory()
                    ->expense()
                    ->for($user)
                    ->for($category)
                    ->hasAttached($tags)
                    ->create(['transaction_date' => self::SCRIBE_EXAMPLE_TRANSACTION_DATE]);
            });
        }
    }
}
