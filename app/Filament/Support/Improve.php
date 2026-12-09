<?php

namespace App\Filament\Support;

use App\Services\Ai\AiException;
use App\Services\Ai\Assistant;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Field;
use Filament\Notifications\Notification;
use Filament\Support\Exceptions\Cancel;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Js;
use Livewire\Component;

/** The "Improve with AI" button. The new wording replaces what is in the box, and Undo brings theirs back. */
class Improve
{
    private const PER_MINUTE = 10;

    private const PER_DAY = 200;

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
            )->visible($visible),
        ];
    }

    /**
     * @param  Closure  $read  Gives where the text is in the page's data, and the text.
     * @param  Closure  $label  Says what it is.
     */
    public static function make(Closure $read, Closure $label, ?Closure $maxLength = null): Action
    {
        return Action::make('improve')->label('Improve with AI')->icon('heroicon-m-sparkles')->color('gray')
            ->visible(fn () => Assistant::improvesFor(auth()->user()))
            ->action(function (Action $action, Assistant $assistant, Component $livewire) use ($read, $label, $maxLength): void {
                [$path, $text] = $action->evaluate($read);
                $text = trim($text);
                $better = self::ask($assistant, $text, $action->evaluate($label), $maxLength ? $action->evaluate($maxLength) : null);

                // The page swaps it in, because only it knows whether they have kept typing.
                $livewire->dispatch('text-improved', id: $livewire->getId(), path: $path, before: $text, after: $better);
            });
    }

    private static function ask(Assistant $assistant, string $text, string $label, ?int $maxLength): string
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
            return $assistant->improve($text, $label, $maxLength);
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
