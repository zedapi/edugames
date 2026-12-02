<?php

namespace App\Filament\Resources\Organizations\Schemas;

use App\Models\Organization;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class OrganizationForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('admin.navigation.organization'))
                ->icon('heroicon-o-user-group')
                ->columns(2)
                ->schema([
                    TextInput::make('name')
                        ->label(__('admin.fields.name'))
                        ->prefixIcon('heroicon-o-user-group')
                        ->required()
                        ->maxLength(160),
                    Select::make('type')
                        ->label(__('admin.fields.type'))
                        ->options(self::typeOptions())
                        ->default('school')
                        ->required()
                        ->native(false),
                    Select::make('owner_user_id')
                        ->label(__('admin.organizations.owner'))
                        ->helperText(__('admin.organizations.owner_help'))
                        ->relationship('owner', 'name')
                        ->searchable()
                        ->preload()
                        ->required(),
                    TextInput::make('contact_phone')
                        ->label(__('admin.fields.phone'))
                        ->prefixIcon('heroicon-o-phone')
                        ->required()
                        ->maxLength(32),
                    // Labels, never a join: a renamed reference row must not rewrite an
                    // issued document, so the address is stored as text.
                    TextInput::make('region_label')
                        ->label(__('organization.checkout.region'))
                        ->required()
                        ->maxLength(120),
                    TextInput::make('district_label')
                        ->label(__('organization.checkout.district'))
                        ->required()
                        ->maxLength(120),
                    TextInput::make('student_count')
                        ->label(__('organization.checkout.student_count'))
                        ->helperText(__('organization.checkout.student_count_hint'))
                        ->numeric()
                        ->minValue(0)
                        ->nullable(),
                    Select::make('status')
                        ->label(__('admin.fields.status'))
                        ->options([
                            'active' => __('organization.licence_statuses.active'),
                            'suspended' => __('organization.seat_statuses.suspended'),
                        ])
                        ->default('active')
                        ->required()
                        ->native(false),
                    Toggle::make('join_requires_approval')
                        ->label(__('admin.organizations.join_requires_approval'))
                        ->helperText(__('admin.organizations.join_requires_approval_help'))
                        ->default(true)
                        ->inline(false),
                ]),
        ]);
    }

    /**
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return collect((array) config('organizations.types', []))
            ->mapWithKeys(fn (string $type): array => [$type => __('organization.types.'.$type)])
            ->all();
    }

    /**
     * An admin-created organization still needs the identifiers the purchase flow
     * would have generated, or the console and the join code cannot work.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function withGeneratedIdentity(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));

        return [
            ...$data,
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'slug' => self::uniqueSlug($name),
        ];
    }

    private static function uniqueSlug(string $name): string
    {
        $base = mb_substr(\Illuminate\Support\Str::slug($name) ?: 'org', 0, 160);
        $slug = $base;
        $suffix = 1;

        while (Organization::withTrashed()->where('slug', $slug)->exists()) {
            $slug = mb_substr($base, 0, 160 - strlen((string) $suffix) - 1).'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }
}
