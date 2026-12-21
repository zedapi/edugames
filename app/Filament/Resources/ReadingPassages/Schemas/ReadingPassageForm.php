<?php

namespace App\Filament\Resources\ReadingPassages\Schemas;

use App\Models\ReadingPassage;
use App\Services\Reading\ReadingPassageText;
use App\Models\EducationGrade;
use App\Support\ContentLanguages;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ReadingPassageForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.reading.sections.passage'))
                ->icon('heroicon-o-book-open')
                ->columns(2)
                ->schema([
                    TextInput::make('title')
                        ->label(__('admin.reading.fields.title'))
                        ->required()
                        ->maxLength(120)
                        ->columnSpanFull(),
                    Select::make('language')
                        ->label(__('admin.reading.fields.language'))
                        ->options(self::languageOptions())
                        ->searchable()
                        ->required()
                        ->default('uz'),
                    Select::make('grade_id')
                        ->label(__('admin.reading.fields.grade'))
                        ->options(self::gradeOptions())
                        ->searchable()
                        ->nullable(),
                    Textarea::make('body')
                        ->label(__('admin.reading.fields.body'))
                        ->required()
                        ->rows(14)
                        ->maxLength(20000)
                        ->rule(static function (): Closure {
                            return static function (string $attribute, mixed $value, Closure $fail): void {
                                $words = ReadingPassageText::wordCount((string) $value);

                                if ($words < 10 || $words > ReadingPassageText::MAX_WORDS) {
                                    $fail(__('speed_reading.errors.body_too_long', ['max' => ReadingPassageText::MAX_WORDS]));
                                }
                            };
                        })
                        ->columnSpanFull(),
                    Select::make('visibility')
                        ->label(__('admin.reading.fields.visibility'))
                        ->options([
                            ReadingPassage::VISIBILITY_PRIVATE => __('admin.reading.visibility.private'),
                            ReadingPassage::VISIBILITY_PUBLIC => __('admin.reading.visibility.public'),
                        ])
                        ->required()
                        ->default(ReadingPassage::VISIBILITY_PUBLIC),
                ]),
        ]);
    }

    /**
     * @return array<string, string>
     */
    /**
     * @return array<int, string>
     */
    private static function gradeOptions(): array
    {
        return EducationGrade::query()
            ->whereNotNull('number')
            ->orderBy('number')
            ->get()
            ->mapWithKeys(static fn (EducationGrade $grade): array => [
                (int) $grade->getKey() => $grade->localizedName(),
            ])
            ->all();
    }

    private static function languageOptions(): array
    {
        $options = [];

        foreach (ContentLanguages::all() as $entry) {
            $options[$entry['code']] = $entry['native'].' ('.$entry['english'].')';
        }

        return $options;
    }
}
