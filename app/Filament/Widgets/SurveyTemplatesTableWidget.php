<?php

namespace App\Filament\Widgets;

use App\Enums\SurveyTemplateStatus;
use App\Enums\SurveyType;
use App\Filament\Resources\SurveyResource;
use App\Filament\Resources\SurveyTemplateResource;
use App\Models\SurveyTemplate;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;

class SurveyTemplatesTableWidget extends BaseWidget
{
    protected static ?int $sort = 3;

    protected int|string|array $columnSpan = 'full';

    public function table(Table $table): Table
    {
        return $table
            ->query(SurveyTemplate::query()->where('type', '!=', SurveyType::INTERNAL_CHECKLIST)->withCount(['questions', 'surveys' => fn (Builder $query) => $query->where('type', '!=', SurveyType::INTERNAL_CHECKLIST)]))
            ->heading(__('survey.manager.tabs.templates'))
            ->columns([
                TextColumn::make('title')
                    ->label(__('survey.template.table.columns.title'))
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                TextColumn::make('status')
                    ->label(__('survey.template.table.columns.status'))
                    ->badge()
                    ->sortable(),
                TextColumn::make('questions_count')
                    ->searchable(false)
                    ->label(__('survey.template.table.columns.questions_count'))
                    ->sortable(),
                TextColumn::make('surveys_count')
                    ->searchable(false)
                    ->label(__('survey.template.table.columns.surveys_count'))
                    ->sortable(),
                IconColumn::make('is_public')
                    ->label(__('survey.template.table.columns.is_public'))
                    ->boolean()
                    ->sortable(),
                TextColumn::make('createdBy.name')
                    ->label(__('survey.template.table.columns.created_by'))
                    ->formatStateUsing(fn ($record): string => $record->createdBy?->displayName() ?? '')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(__('survey.template.table.columns.created_at'))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->options(SurveyTemplateStatus::class)
                    ->label(__('survey.template.table.filters.status')),
                TernaryFilter::make('is_public')
                    ->label(__('survey.template.table.filters.is_public')),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('view')
                        ->label('View')
                        ->icon('heroicon-o-eye')
                        ->url(fn (SurveyTemplate $record): string => SurveyTemplateResource::getUrl('view', ['record' => $record])),
                    Action::make('edit')
                        ->label('Edit')
                        ->icon('heroicon-o-pencil')
                        ->url(fn (SurveyTemplate $record): string => SurveyTemplateResource::getUrl('edit', ['record' => $record])),
                    Action::make('create_survey')
                        ->label(__('survey.template.actions.create_survey'))
                        ->icon('heroicon-o-paper-airplane')
                        ->color('success')
                        ->url(fn (SurveyTemplate $record): string => SurveyResource::getUrl('create', ['template' => $record->id]))
                        ->visible(fn (SurveyTemplate $record): bool => $record->status === SurveyTemplateStatus::ACTIVE),
                    Action::make('duplicate')
                        ->authorize('create')
                        ->label(__('survey.template.actions.duplicate'))
                        ->icon('heroicon-o-document-duplicate')
                        ->color('gray')
                        ->action(fn (SurveyTemplate $record) => redirect(SurveyTemplateResource::getUrl('edit', ['record' => $record->duplicate(auth()->id())]))),
                    DeleteAction::make()
                        ->authorize('delete'),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                ]),
            ])
            ->headerActions([
                Action::make('create')
                    ->label('Create Template')
                    ->icon('heroicon-o-plus')
                    ->url(SurveyTemplateResource::getUrl('create')),
            ])
            ->emptyStateHeading(__('survey.template.table.empty_state.heading'))
            ->emptyStateDescription(__('survey.template.table.empty_state.description'))
            ->defaultSort('created_at', 'desc')
            ->recordUrl(fn (SurveyTemplate $record): string => SurveyTemplateResource::getUrl('view', ['record' => $record]));
    }
}
