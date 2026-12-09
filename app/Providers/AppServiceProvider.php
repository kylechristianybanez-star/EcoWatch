<?php

namespace App\Providers;

use App\Models\TruckRoute;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Safe old_text() / old_list() helpers for forms.
        require_once app_path('Support/helpers.php');
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Pagination links use our own simple view (resources/views/vendor/pagination/ecowatch.blade.php).
        Paginator::defaultView('vendor.pagination.ecowatch');
        Schema::defaultStringLength(191);

        // Every CGSO page shows a clear message when a route has lost its truck or barangay.
        View::composer('layouts.admin', function ($view) {
            $routesNeedingReassignment = TruckRoute::needingReassignment()
                ->with(['truck', 'barangay'])
                ->orderBy('name')
                ->get();

            $view->with('routesNeedingReassignment', $routesNeedingReassignment);
        });
    }
}
