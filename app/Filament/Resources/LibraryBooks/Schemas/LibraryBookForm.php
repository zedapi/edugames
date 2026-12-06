<?php

namespace App\Filament\Resources\LibraryBooks\Schemas;

use App\Enums\LibraryAccessLevel;
use App\Enums\LibraryBookType;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\EducationTopic;
use App\Models\LibraryBook;
use App\Services\Library\LibraryBookManagementService;
use App\Support\ContentLanguages;
use App\Support\LibrarySupport;
use App\Support\UploadPolicy;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class LibraryBookForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.library.sections.book'))
                ->icon('heroicon-o-book-open')
                ->columns(2)
                ->schema([
                    TextInput::make('title')
                        ->label(__('admin.library.fields.title'))
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),
                    Select::make('language')
                        ->label(__('admin.library.fields.language'))
                        ->options(self::languageOptions())
                        ->required()
                        ->searchable()
                        ->default('uz'),
                    Select::make('book_type')
                        ->label(__('admin.library.fields.book_type'))
                        ->options(self::typeOptions())
                        ->required()
                        ->default(LibraryBookType::Textbook->value),
                    Select::make('access_level')
                        ->label(__('admin.library.fields.access_level'))
                        ->options(self::accessOptions())
                        // Backstop for a crafted submission: the service refuses `paid`
                        // outright, and this turns that refusal into a field error.
                        ->rules(['in:'.implode(',', array_keys(self::accessOptions()))])
                        ->required()
                        ->helperText(LibrarySupport::paidAccessEnabled()
                            ? __('admin.library.fields.access_level_paid_default')
                            : __('admin.library.fields.access_level_free_default'))
                        // Charging on: the default is paid. Charging off: paid is not
                        // offered, so the only remaining choice, free, is the default.
                        ->default(LibrarySupport::paidAccessEnabled()
                            ? LibraryAccessLevel::Paid->value
                            : LibraryAccessLevel::Free->value),
                    Select::make('subject_id')
                        ->label(__('admin.library.fields.subject'))
                        ->options(fn (): array => EducationSubject::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->required(),
                    Select::make('topic_id')
                        ->label(__('admin.library.fields.topic'))
                        ->helperText(__('admin.library.fields.topic_help'))
                        // Shared catalogue only: `education_topics` also holds private user
                        // topics, and one of those cascades away when its owner is deleted.
                        ->options(fn (Get $get): array => EducationTopic::query()
                            ->whereNull('user_id')
                            ->when($get('subject_id'), fn ($query, $subject) => $query->where('subject_id', $subject))
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->searchable(),
                    Select::make('grade_ids')
                        ->label(__('admin.library.fields.grades'))
                        ->options(fn (): array => EducationGrade::query()->orderBy('number')->pluck('name', 'id')->all())
                        ->multiple()
                        ->required()
                        ->columnSpanFull(),
                    Textarea::make('authors')
                        ->label(__('admin.library.fields.authors'))
                        ->helperText(__('admin.library.fields.authors_help'))
                        ->rows(2)
                        ->columnSpanFull(),
                    Textarea::make('description')
                        ->label(__('admin.library.fields.description'))
                        ->rows(4)
                        ->columnSpanFull(),
                ]),

            Section::make(__('admin.library.sections.files'))
                ->icon('heroicon-o-document-arrow-up')
                ->columns(2)
                ->schema([
                    FileUpload::make('pdf')
                        ->label(__('admin.library.fields.pdf'))
                        ->helperText(__('admin.library.fields.pdf_help'))
                        ->acceptedFileTypes(['application/pdf'])
                        ->maxSize(LibrarySupport::panelPdfMaxKb())
                        // Filament never writes to disk: the raw file goes to the service so
                        // the media pipeline stays the single path.
                        ->storeFiles(false)
                        ->required(fn (?object $record): bool => $record === null),
                    FileUpload::make('cover')
                        ->label(__('admin.library.fields.cover'))
                        ->helperText(__('admin.library.fields.cover_help'))
                        ->image()
                        ->acceptedFileTypes(UploadPolicy::displayImageMimetypes())
                        ->maxSize(UploadPolicy::configuredImageMaxKb())
                        ->storeFiles(false),
                    // An empty file input still posts its key as null, so "the key is
                    // present" cannot mean "cleared"; only this flag can.
                    Toggle::make('remove_cover')
                        ->label(__('admin.library.fields.remove_cover'))
                        ->dehydrated()
                        ->default(false)
                        ->visibleOn('edit'),
                    Placeholder::make('pages_count')
                        ->label(__('admin.library.fields.pages_count'))
                        ->content(function (?object $record): string {
                            if (! $record instanceof LibraryBook) {
                                return __('admin.library.fields.pages_unknown');
                            }

                            $pages = app(LibraryBookManagementService::class)->displayedPageCount($record);

                            return $pages === null
                                ? __('admin.library.fields.pages_unknown')
                                : (string) $pages;
                        })
                        ->visibleOn('edit'),
                ]),

            Section::make(__('admin.library.sections.provenance'))
                ->icon('heroicon-o-shield-check')
                ->columns(2)
                ->collapsed()
                ->schema([
                    TextInput::make('publisher')->label(__('admin.library.fields.publisher'))->maxLength(255),
                    TextInput::make('publish_year')
                        ->label(__('admin.library.fields.publish_year'))
                        ->numeric()
                        ->minValue(1900)
                        ->maxValue(2100),
                    TextInput::make('isbn')->label(__('admin.library.fields.isbn'))->maxLength(20),
                    TextInput::make('source_url')
                        ->label(__('admin.library.fields.source_url'))
                        ->helperText(__('admin.library.fields.source_url_help'))
                        ->url()
                        // The service stores `https://` only and drops anything else. Without
                        // this rule an `http://` link passes the form, is silently nulled, and
                        // the operator believes the provenance was recorded.
                        ->rule('starts_with:https://')
                        ->maxLength(500),
                    Textarea::make('rights_note')
                        ->label(__('admin.library.fields.rights_note'))
                        ->helperText(__('admin.library.fields.rights_note_help'))
                        ->rows(3)
                        ->columnSpanFull(),
                    TextInput::make('sort_order')->label(__('admin.library.fields.sort_order'))->numeric()->default(0),
                ]),
        ]);
    }

    /**
     * @return array<string, string>
     */
    public static function languageOptions(): array
    {
        return collect(ContentLanguages::all())
            ->mapWithKeys(static fn (array $language): array => [$language['code'] => $language['native']])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return collect(LibraryBookType::cases())
            ->mapWithKeys(static fn (LibraryBookType $type): array => [$type->value => __('library.types.'.$type->value)])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    public static function accessOptions(): array
    {
        return collect(LibraryAccessLevel::cases())
            ->filter(static fn (LibraryAccessLevel $level): bool => $level !== LibraryAccessLevel::Paid
                || LibrarySupport::paidAccessEnabled())
            ->mapWithKeys(static fn (LibraryAccessLevel $level): array => [$level->value => __('library.access.'.$level->value)])
            ->all();
    }
}
