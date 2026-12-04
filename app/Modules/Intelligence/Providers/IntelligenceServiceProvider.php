<?php

namespace App\Modules\Intelligence\Providers;

use App\Modules\Intelligence\Application\AssistantConversationApplicationService;
use App\Modules\Intelligence\Application\AssistantConversationReceiver;
use App\Modules\Intelligence\Application\AnalyticsApplicationService;
use App\Modules\Intelligence\Application\AnalyticsConversationReceiver;
use Illuminate\Support\ServiceProvider;

final class IntelligenceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(AssistantConversationReceiver::class, AssistantConversationApplicationService::class);
        $this->app->bind(AnalyticsConversationReceiver::class, AnalyticsApplicationService::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__.'/../Routes/api.php');
    }
}
