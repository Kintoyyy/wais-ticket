<?php

namespace App\Filament\Support;

use App\Models\Telco;
use App\Services\Ai\AiException;
use App\Services\Ai\Assistant;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Field;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Cancel;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Livewire\Component;

/** The "Improve with AI" button. The new wording replaces what is in the box, and Undo brings theirs back. */
class Improve
{
    private const PER_MINUTE = 10;

    private const PER_DAY = 200;

    /** Lets a box say what belongs in it, so the AI shapes the text to fit: ->aiGuide('One service per line, as a list.') */
    public static function register(): void
    {
        Field::macro('aiGuide', function (string $guide): Field {
            /** @var Field $this */
            return $this->viewData(['aiGuide' => $guide]);
        });
    }

    /** For a text box. @return list<Action> */
    public static function actions(): array
    {
        // Boxes without a label have nowhere to put them.
        $visible = fn (Field $component) => ! $component->isDisabled() && ! $component->isLabelHidden() && Assistant::improvesFor(auth()->user());

        return [
            Action::make('undoImprove')->label('Undo')->icon('heroicon-m-arrow-uturn-left')->color('gray')->visible($visible)
                ->alpineClickHandler(fn (Field $component) => '$store.improved.undo($wire, '.Js::from($component->getStatePath()).')')
                ->extraAttributes(fn (Field $component) => ['x-cloak' => true, 'x-show' => '$store.improved.can($wire, '.Js::from($component->getStatePath()).')']),
            self::make(
                fn (Field $component): array => [$component->getStatePath(), (string) $component->getState()],
                fn (Field $component): string => strip_tags((string) $component->getLabel()),
                fn (Field $component): ?int => method_exists($component, 'getMaxLength') ? $component->getMaxLength() : null,
                fn (Field $component): array => self::about($component),
            )->visible($visible),
        ];
    }

    /**
     * @param  Closure  $read  Gives where the text is in the page's data, and the text.
     * @param  Closure  $label  Says what it is.
     * @param  Closure|null  $about  Gives more about the box: what belongs in it and who reads it.
     */
    public static function make(Closure $read, Closure $label, ?Closure $maxLength = null, ?Closure $about = null): Action
    {
        return Action::make('improve')->label('Improve with AI')->icon('heroicon-m-sparkles')->color('gray')
            ->visible(fn () => Assistant::improvesFor(auth()->user()))
            ->action(function (Action $action, Assistant $assistant, Component $livewire) use ($read, $label, $maxLength, $about): void {
                [$path, $text] = $action->evaluate($read);
                $text = trim($text);
                $better = self::ask($assistant, $text, $action->evaluate($label), $maxLength ? $action->evaluate($maxLength) : null, [
                    'written_by' => Filament::getCurrentPanel()?->getId() === 'portal' ? 'Staff of a company we support, writing to our support team' : 'Our support team',
                    ...($about ? $action->evaluate($about) : []),
                ]);

                if ($better === $text) {
                    Notification::make()->success()->title('It already reads well')->send();

                    return;
                }

                // The page swaps it in, because only it knows whether they have kept typing.
                $livewire->dispatch('text-improved', id: $livewire->getId(), path: $path, before: $text, after: $better);
            });
    }

    /**
     * What the box itself says about what goes in it.
     *
     * @return array<string, string|null>
     */
    private static function about(Field $component): array
    {
        $plain = fn (mixed $text): ?string => filled($text) ? trim(strip_tags($text instanceof Htmlable ? $text->toHtml() : (string) $text)) : null;
        $model = $component->getModel();

        return [
            'form' => $model ? Str::of(class_basename($model))->replace(class_basename(Telco::class), 'Company')->headline()->lower()->toString() : null,
            'what_belongs_in_it' => $component->getViewData()['aiGuide'] ?? null,
            'example_from_the_box' => method_exists($component, 'getPlaceholder') ? $plain($component->getPlaceholder()) : null,
        ];
    }

    /** @param  array<string, string|null>  $about */
    private static function ask(Assistant $assistant, string $text, string $label, ?int $maxLength, array $about): string
    {
        $user = auth()->id();

        if ($text === '') {
            self::stop('Write something first');
        }

        if (RateLimiter::tooManyAttempts("improve:{$user}", self::PER_MINUTE) || RateLimiter::tooManyAttempts("improve-day:{$user}", self::PER_DAY)) {
            self::stop('You have used this a lot', 'Try again later.');
        }

        RateLimiter::hit("improve:{$user}");
        RateLimiter::hit("improve-day:{$user}", 86400);

        try {
            return $assistant->improve($text, $label, $maxLength, $about);
        } catch (AiException $e) {
            // Only we can fix the key or the credit.
            self::stop('It could not be improved', auth()->user()->isStaff() ? $e->getMessage() : 'Try again later.');
        }
    }

    private static function stop(string $title, ?string $body = null): never
    {
        Notification::make()->warning()->title($title)->body($body)->send();

        throw new Cancel;
    }
}
