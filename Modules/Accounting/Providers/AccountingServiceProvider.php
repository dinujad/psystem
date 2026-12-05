<?php

namespace Modules\Accounting\Providers;

use App\Utils\ModuleUtil;
use Illuminate\Database\Eloquent\Factory;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;

use Illuminate\Support\ServiceProvider;

class AccountingServiceProvider extends ServiceProvider
{
    /**
     * Indicates if loading of the provider is deferred.
     *
     * @var bool
     */
    protected $defer = false;

    /**
     * Boot the application events.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerTranslations();
        $this->registerConfig();
        $this->registerViews();
        $this->registerFactories();
        $this->loadMigrationsFrom(__DIR__ . '/../Database/Migrations');
        $this->registerAccountingMaps();

        //TODO:Remove sidebar
        view::composer(['accounting::layouts.partials.sidebar'], function ($view) {
                if (auth()->user()->can('superadmin')) {
                    $__is_accounting_enabled = true;
                } else {
                    $business_id = session()->get('user.business_id');
                    $module_util = new ModuleUtil();
                    $__is_accounting_enabled = (boolean)$module_util->hasThePermissionInSubscription($business_id, 'accounting_module');
                }

                $view->with(compact('__is_accounting_enabled'));
            });
    }

    /**
     * Apply the linked chart accounts when a sale, purchase, expense, or payment is saved.
     */
    protected function registerAccountingMaps()
    {
        Event::listen(\App\Events\ExpenseCreatedOrModified::class, \Modules\Accounting\Listeners\MapExpenseTransactions::class);
        Event::listen(\App\Events\PurchaseCreatedOrModified::class, \Modules\Accounting\Listeners\MapPurchaseTransaction::class);
        Event::listen(\App\Events\SellCreatedOrModified::class, \Modules\Accounting\Listeners\MapSellTransaction::class);
        Event::listen(\App\Events\TransactionPaymentAdded::class, \Modules\Accounting\Listeners\MapPaymentTransaction::class);
        Event::listen(\App\Events\TransactionPaymentUpdated::class, \Modules\Accounting\Listeners\MapPaymentTransaction::class);
        Event::listen(\App\Events\TransactionPaymentDeleted::class, \Modules\Accounting\Listeners\MapPaymentTransaction::class);

        $this->registerAutoPosting();
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        $this->app->singleton(\Modules\Accounting\Services\AccountProvisioner::class);
        $this->app->singleton(\Modules\Accounting\Services\Posting\PostingQueue::class);

        $this->commands([
            \Modules\Accounting\Console\SyncJournalPaymentAccounts::class,
            \Modules\Accounting\Console\RepairLedger::class,
        ]);
    }

    /**
     * Keep the journal in step with sales, purchases, expenses and payments:
     * any save or delete queues the record, and the queue posts it once after
     * the response (see PostingQueue / AutoPostingService).
     */
    protected function registerAutoPosting()
    {
        $queue = function () {
            return $this->app->make(\Modules\Accounting\Services\Posting\PostingQueue::class);
        };

        $onTransaction = function ($transaction) use ($queue) {
            if (\Modules\Accounting\Services\Posting\AutoPostingService::handles($transaction->type ?? null)) {
                $queue()->transaction($transaction->id);
            }
        };
        \App\Transaction::saved($onTransaction);
        \App\Transaction::deleted($onTransaction);

        $onPayment = function ($payment) use ($queue) {
            $queue()->payment($payment->id);
        };
        \App\TransactionPayment::saved($onPayment);
        \App\TransactionPayment::deleted($onPayment);

        $this->app->terminating(function () use ($queue) {
            $queue()->flush();
        });
    }

    /**
     * Register config.
     *
     * @return void
     */
    protected function registerConfig()
    {
        $this->publishes([
            __DIR__.'/../Config/config.php' => config_path('accounting.php'),
        ], 'config');
        $this->mergeConfigFrom(
            __DIR__.'/../Config/config.php',
            'accounting'
        );
    }

    /**
     * Register views.
     *
     * @return void
     */
    public function registerViews()
    {
        $viewPath = resource_path('views/modules/accounting');

        $sourcePath = __DIR__.'/../Resources/views';

        $this->publishes([
            $sourcePath => $viewPath
        ], 'views');

        $this->loadViewsFrom(array_merge(array_map(function ($path) {
            return $path . '/modules/accounting';
        }, \Config::get('view.paths')), [$sourcePath]), 'accounting');
    }

    /**
     * Register translations.
     *
     * @return void
     */
    public function registerTranslations()
    {
        $langPath = resource_path('lang/modules/accounting');

        if (is_dir($langPath)) {
            $this->loadTranslationsFrom($langPath, 'accounting');
        } else {
            $this->loadTranslationsFrom(__DIR__ .'/../Resources/lang', 'accounting');
        }
    }

    /**
     * Register an additional directory of factories.
     *
     * @return void
     */
    public function registerFactories()
    {
        if (! app()->environment('production')) {
            app(Factory::class)->load(__DIR__ . '/../Database/factories');
        }
    }

    /**
     * Get the services provided by the provider.
     *
     * @return array
     */
    public function provides()
    {
        return [];
    }
}
