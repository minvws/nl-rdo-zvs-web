<?php

declare(strict_types=1);

use App\Enums\Authorization\Permission;
use App\Enums\RouteName;
use App\Facades\ActiveDepartment;
use App\Facades\Authentication;
use App\Facades\DisplayDate;
use App\Facades\Form;
use App\Facades\Otp;
use App\Facades\Sort;
use Illuminate\Support\Facades\Facade;

return [

    /*
    |--------------------------------------------------------------------------
    | Application Name
    |--------------------------------------------------------------------------
    |
    | This value is the name of your application, which will be used when the
    | framework needs to place the application's name in a notification or
    | other UI elements where an application name needs to be displayed.
    |
    */

    'name' => env('APP_NAME'),

    /*
    |--------------------------------------------------------------------------
    | Application Environment
    |--------------------------------------------------------------------------
    |
    | This value determines the "environment" your application is currently
    | running in. This may determine how you prefer to configure various
    | services the application utilizes. Set this in your ".env" file.
    |
    */

    'env' => env('APP_ENV', 'production'),

    /*
    |--------------------------------------------------------------------------
    | Application Debug Mode
    |--------------------------------------------------------------------------
    |
    | When your application is in debug mode, detailed error messages with
    | stack traces will be shown on every error that occurs within your
    | application. If disabled, a simple generic error page is shown.
    |
    */

    'debug' => (bool) env('APP_DEBUG', false),

    /*
    |--------------------------------------------------------------------------
    | Application URL
    |--------------------------------------------------------------------------
    |
    | This URL is used by the console to properly generate URLs when using
    | the Artisan command line tool. You should set this to the root of
    | the application so that it's available within Artisan commands.
    |
    */

    'url' => env('APP_URL', 'http://localhost'),

    'frontend_url' => env('FRONTEND_URL', 'http://localhost'),

    'trusted_hosts' => env('TRUSTED_HOSTS', 'localhost'), // also supports a comma separated list

    /*
    |--------------------------------------------------------------------------
    | Application Timezone
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default timezone for your application, which
    | will be used by the PHP date and date-time functions. The timezone
    | is set to "UTC" by default as it is suitable for most use cases.
    |
    */

    'timezone' => 'UTC',
    'display_timezone' => 'Europe/Amsterdam',

    /*
    |--------------------------------------------------------------------------
    | Application Locale Configuration
    |--------------------------------------------------------------------------
    |
    | The application locale determines the default locale that will be used
    | by Laravel's translation / localization methods. This option can be
    | set to any locale for which you plan to have translation strings.
    |
    */

    'locale' => 'nl',

    'fallback_locale' => 'en',

    'faker_locale' => 'nl_NL',

    /*
    |--------------------------------------------------------------------------
    | Encryption Key
    |--------------------------------------------------------------------------
    |
    | This key is utilized by Laravel's encryption services and should be set
    | to a random, 32 character string to ensure that all encrypted values
    | are secure. You should do this prior to deploying the application.
    |
    */

    'cipher' => 'AES-256-CBC',

    'key' => env('APP_KEY'),

    'previous_keys' => [],

    /*
    |--------------------------------------------------------------------------
    | Maintenance Mode Driver
    |--------------------------------------------------------------------------
    |
    | These configuration options determine the driver used to determine and
    | manage Laravel's "maintenance mode" status. The "cache" driver will
    | allow maintenance mode to be controlled across multiple machines.
    |
    | Supported drivers: "file", "cache"
    |
    */

    'maintenance' => [
        'driver' => 'file',
        'store' => 'database',
    ],

    'pagination' => [
        'items_per_page' => 20,
        'contact_items_per_page' => 100,
        'export_items_per_page' => 100,
        'user_items_per_page' => 200,
    ],

    'rate_limit' => [
        'max_attempts' => env('RATE_LIMIT_MAX_ATTEMPTS', 5),
        'decay_seconds' => env('RATE_LIMIT_DECAY_SECONDS', 60),
    ],

    'aliases' => Facade::defaultAliases()->merge([
        'ActiveDepartment' => ActiveDepartment::class,
        'Authentication' => Authentication::class,
        'DisplayDate' => DisplayDate::class,
        'Form' => Form::class,
        'Otp' => Otp::class,
        'Permission' => Permission::class,
        'RouteName' => RouteName::class,
        'Sort' => Sort::class,
    ])->toArray(),

    'petition_number_pattern' => env('PETITION_NUMBER_PATTERN', '/^\d{4}[A-Z]\d{5}$/'),

/*
|--------------------------------------------------------------------------
| Feature Flags
|--------------------------------------------------------------------------
*/
    'features' => [
        'term_engine_v2' => env('TERM_ENGINE_V2_ENABLED', false),
        // Petition variants that can be used for new petition types. Every variant must be listed.
        'petition_variants' => [
            'beroep' => true,
            'bezwaar' => true,
            'woo_verzoek' => true,
            'klacht' => true,
            'verzet' => env('PETITION_VARIANT_VERZET_ENABLED', false),
            'civiele_procedure' => env('PETITION_VARIANT_CIVIELE_PROCEDURE_ENABLED', false),
            'herziening_bob' => env('PETITION_VARIANT_HERZIENING_BOB_ENABLED', true),
        ],
    ],

];
