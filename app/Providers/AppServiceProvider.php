<?php

namespace App\Providers;

use App\Contracts\SpeechToText;
use App\Contracts\TaskExtractor;
use App\Listeners\TaskNotificationSubscriber;
use App\Voice\OpenAiCompatibleTaskExtractor;
use App\Voice\OpenAiCompatibleTranscriber;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(SpeechToText::class, OpenAiCompatibleTranscriber::class);
        $this->app->bind(TaskExtractor::class, OpenAiCompatibleTaskExtractor::class);
    }

    public function boot(): void
    {
        Event::subscribe(TaskNotificationSubscriber::class);
    }
}