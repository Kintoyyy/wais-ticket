<?php

namespace App\Filament\Support;

use App\Models\IssueType;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;

/** Asks only what the chosen issue needs. */
class IssueQuestions
{
    public static function fields(): Group
    {
        return Group::make(fn (Get $get): array => self::for($get('issue_type_id')))->key('issueQuestions');
    }

    /** @return list<Field> */
    private static function for(mixed $issueTypeId): array
    {
        $questions = $issueTypeId ? IssueType::find($issueTypeId)?->questions : null;

        return array_map(function (array $q): Field {
            $name = "answers.{$q['key']}";
            $field = match ($q['type'] ?? 'text') {
                'select' => Select::make($name)->options(array_combine($q['options'] ?? [], $q['options'] ?? [])),
                'long' => Textarea::make($name)->rows(3)->maxLength(5000),
                'number' => TextInput::make($name)->numeric()->minValue(0),
                default => TextInput::make($name)->hintActions(Improve::actions())->maxLength(255),
            };

            return $field->label($q['label'])->required((bool) ($q['required'] ?? false))
                // Already answered by picking the device.
                ->hidden(fn (Get $get) => ($q['device'] ?? false) && filled($get('asset_id')));
        }, array_values($questions ?? []));
    }

    /** @return array<string, string> question => answer, for display */
    public static function answered(?IssueType $type, ?array $answers): array
    {
        return collect($type?->questions ?? [])
            ->mapWithKeys(fn (array $q) => [$q['label'] => $answers[$q['key']] ?? null])
            ->filter(fn ($v) => filled($v))
            ->map(fn ($v) => (string) $v)
            ->all();
    }
}
