<?php

namespace App\Providers;

use App\Models\Activity;
use App\Models\Book;
use App\Models\Comment;
use App\Models\Follow;
use App\Models\Review;
use App\Models\User;
use App\Models\UserBook;
use App\Observers\FollowObserver;
use App\Observers\ReviewObserver;
use App\Observers\UserBookObserver;
use App\Services\Amazon\AmazonProviderFactory;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\ServiceProvider;
use L5Swagger\GeneratorFactory;
use OpenApi\Analysers\AttributeAnnotationFactory;
use OpenApi\Analysers\DocBlockAnnotationFactory;
use OpenApi\Analysers\ReflectionAnalyser;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Register Amazon Provider Factory as singleton
        $this->app->singleton(AmazonProviderFactory::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Disable data wrapping for all JSON resources
        JsonResource::withoutWrapping();

        // Broadcast channels load here, not in withRouting's `then`: that callback is skipped once
        // routes are cached (production), which left /broadcasting/auth answering 403 to everyone.
        // The auth route itself is a custom one in routes/api.php (auth:sanctum).
        require base_path('routes/channels.php');

        // L5-Swagger 10+ defaults to an attributes-only analyser, which silently drops this API's
        // @OA\ docblocks. Injected only when the generator is resolved: setting it eagerly (here or
        // in config/l5-swagger.php) leaves an object in the config repository and breaks `config:cache`.
        $this->app->beforeResolving(GeneratorFactory::class, function () {
            config(['l5-swagger.documentations.default.scanOptions.analyser' => new ReflectionAnalyser([
                new AttributeAnnotationFactory,
                new DocBlockAnnotationFactory,
            ])]);
        });

        // Configure morph map for polymorphic relations (Activity->subject, Notification->notifiable)
        Relation::enforceMorphMap([
            'Activity' => Activity::class,
            'Book' => Book::class,
            'Comment' => Comment::class,
            'Review' => Review::class,
            'User' => User::class,
        ]);

        // Override the reset password URL sent in email to point to frontend page
        ResetPassword::createUrlUsing(function ($user, string $token) {
            return config('app.frontend_url', config('app.url'))
                .'/reset-password?token='.$token
                .'&email='.urlencode($user->email);
        });

        // Listeners in app/Listeners are auto-discovered: registering them here too runs them twice

        // Register observers for activity feed
        UserBook::observe(UserBookObserver::class);
        Review::observe(ReviewObserver::class);
        Follow::observe(FollowObserver::class);
    }
}
