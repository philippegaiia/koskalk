<?php

namespace App\Filament\Resources\Plans\Schemas;

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

class PlanForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Plan')
                    ->description('Product access configuration. Limits are enforced by the public app and can be adjusted without changing code.')
                    ->icon(Heroicon::OutlinedRectangleStack)
                    ->schema([
                        TextInput::make('name')
                            ->required()
                            ->maxLength(255),
                        TextInput::make('slug')
                            ->required()
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        TextInput::make('display_order')
                            ->numeric()
                            ->inputMode('numeric')
                            ->step(1)
                            ->default(0),
                        Toggle::make('is_active')
                            ->label('Active')
                            ->default(true),
                        Toggle::make('is_default')
                            ->label('Default for new/free users')
                            ->default(false),
                        Textarea::make('description')
                            ->rows(3)
                            ->columnSpanFull(),
                    ])
                    ->columns([
                        'md' => 2,
                    ]),
                Section::make(__('plans.features.title'))
                    ->schema([
                        Select::make('allows_collaboration')
                            ->label(__('plans.features.collaboration'))
                            ->options([1 => __('plans.features.enabled'), 0 => __('plans.features.disabled')])
                            ->placeholder(__('plans.features.not_configured'))
                            ->native(false),
                        Select::make('allows_production_bench')
                            ->label(__('plans.features.production_bench'))
                            ->options([1 => __('plans.features.enabled'), 0 => __('plans.features.disabled')])
                            ->placeholder(__('plans.features.not_configured'))
                            ->helperText(__('plans.features.production_bench_help'))
                            ->native(false),
                    ])
                    ->columns(['md' => 2]),
                Section::make('Billing')
                    ->description('Map a paid plan to the Paddle product and price IDs. Leave empty for a free/internal plan.')
                    ->icon(Heroicon::CreditCard)
                    ->schema([
                        TextInput::make('paddle_product_id')
                            ->label('Paddle product ID')
                            ->placeholder('pro_...')
                            ->maxLength(255),
                        TextInput::make('paddle_price_id')
                            ->label('Paddle price ID')
                            ->placeholder('pri_...')
                            ->maxLength(255)
                            ->unique(ignoreRecord: true),
                        Select::make('billing_interval')
                            ->options([
                                'month' => 'Monthly',
                                'year' => 'Yearly',
                            ])
                            ->native(false),
                        TextInput::make('price_label')
                            ->placeholder('EUR 9 / month')
                            ->maxLength(255),
                    ])
                    ->columns([
                        'md' => 2,
                    ]),
                Section::make('Limits')
                    ->description(__('plans.limits.description'))
                    ->icon(Heroicon::AdjustmentsHorizontal)
                    ->schema([
                        Repeater::make('limits')
                            ->relationship(modifyQueryUsing: fn (Builder $query): Builder => $query->where('key', '!=', 'saved_formula_history'))
                            ->schema([
                                Select::make('key')
                                    ->options([
                                        'saved_recipes' => 'Saved recipes',
                                        'workspace_members' => __('plans.limits.workspace_members'),
                                        'private_ingredients' => 'Private ingredients',
                                        'formula_items_per_recipe' => __('plans.limits.formula_items_per_recipe'),
                                        'production_batches' => 'Production batches',
                                        'media_assets' => 'Media assets',
                                        'media_labels' => 'Media labels',
                                    ])
                                    ->native(false)
                                    ->required()
                                    ->distinct()
                                    ->disableOptionsWhenSelectedInSiblingRepeaterItems(),
                                TextInput::make('value')
                                    ->label(__('plans.limits.value'))
                                    ->numeric()
                                    ->inputMode('numeric')
                                    ->minValue(0)
                                    ->step(1)
                                    ->helperText(__('plans.limits.empty_unlimited')),
                            ])
                            ->columns([
                                'md' => 2,
                            ])
                            ->defaultItems(2)
                            ->addActionLabel('Add limit')
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
