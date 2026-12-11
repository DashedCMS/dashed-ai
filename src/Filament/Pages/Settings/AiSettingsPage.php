<?php

namespace Dashed\DashedAi\Filament\Pages\Settings;

use Filament\Pages\Page;
use Filament\Actions\Action;
use Filament\Schemas\Schema;
use Dashed\DashedAi\AiManager;
use Dashed\DashedAi\Facades\Ai;
use Dashed\DashedCore\Classes\Sites;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Toggle;
use Dashed\DashedAi\Enums\AiCapability;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Dashed\DashedAi\Logging\AiLogSettings;
use Filament\Schemas\Contracts\HasSchemas;
use Dashed\DashedCore\Models\Customsetting;
use Filament\Infolists\Components\TextEntry;
use Dashed\DashedCore\Traits\HasSettingsPermission;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Dashed\DashedMarketing\Jobs\BulkGenerateMetaJob;
use Dashed\DashedAi\Filament\Resources\AiLogResource;
use Dashed\DashedAi\Jobs\GenerateToneOfVoiceBriefJob;
use Dashed\DashedAi\Jobs\CreateAltTextsForAllMediaItems;

class AiSettingsPage extends Page implements HasSchemas
{
    use \Dashed\DashedCore\Filament\Concerns\TranslatesPageLabels;
    use HasSettingsPermission;
    use InteractsWithSchemas;

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'AI Instellingen';

    protected string $view = 'dashed-core::settings.pages.default-settings';

    public array $data = [];

    public function mount(): void
    {
        $formData = [
            // Installatiebreed, op de eerste site.
            'ai_log_store_content' => AiLogSettings::storeContent(),
            'ai_log_max_content_chars' => AiLogSettings::maxContentChars(),
            'ai_usd_eur_rate' => AiLogSettings::usdEurRate(),
            'ai_pricing_overrides' => AiLogSettings::pricingOverrides(),
            'ai_monthly_budget_usd' => AiLogSettings::monthlyBudgetUsd() ?: null,
        ];

        foreach (Sites::getSites() as $site) {
            $sid = $site['id'];

            $formData["ai_default_provider_{$sid}"] = Customsetting::get('ai_default_provider', $sid);
            $formData["create_alt_text_for_new_uploaded_images_{$sid}"] = (bool) Customsetting::get('create_alt_text_for_new_uploaded_images', $sid);
            $formData["fal_api_key_{$sid}"] = Customsetting::get('fal_api_key', $sid);
            $formData["ai_tone_of_voice_brief_{$sid}"] = Customsetting::get('ai_tone_of_voice_brief', $sid);
            $formData["ai_tone_of_voice_brief_manual_override_{$sid}"] = Customsetting::get('ai_tone_of_voice_brief_manual_override', $sid);
            $formData["ai_tone_of_voice_max_age_days_{$sid}"] = (int) Customsetting::get('ai_tone_of_voice_max_age_days', $sid, 30);
        }

        $manager = app(AiManager::class);
        foreach ($manager->providers() as $provider) {
            foreach ($provider->settingsSchema() as $component) {
                if (method_exists($component, 'getName')) {
                    $name = $component->getName();
                    $formData[$name] = Customsetting::get($name);
                }
            }
        }

        $this->form->fill($formData);
    }

    public function form(Schema $schema): Schema
    {
        $manager = app(AiManager::class);
        $providerOptions = [];
        foreach ($manager->providers() as $provider) {
            $providerOptions[$provider->name()] = $provider->label();
        }

        $tabs = [];

        foreach (Sites::getSites() as $site) {
            $sid = $site['id'];

            $tabs[] = Tab::make($sid)
                ->label(ucfirst($site['name']))
                ->schema([
                    Section::make(__('Algemeen'))
                        ->description(__('Kies de standaard AI provider. De tone-of-voice Brief hieronder is de enige merk-context die bij elke AI-aanroep wordt meegegeven.'))
                        ->schema([
                            Select::make("ai_default_provider_{$sid}")
                                ->label(__('Standaard AI provider'))
                                ->options($providerOptions)
                                ->placeholder(__('Automatisch (eerste beschikbare)'))
                                ->helperText(__('Als deze niet beschikbaar is, wordt automatisch een andere verbonden provider gebruikt.')),
                            Toggle::make("create_alt_text_for_new_uploaded_images_{$sid}")
                                ->label(__('Automatisch alt-teksten genereren voor nieuwe uploads'))
                                ->helperText(__('Let op: elke afbeelding die iemand in het beheer of de app uploadt is dan één betaalde AI-aanroep (vision), die de alt-tekst in elke taal van de site in één keer vult. Imports, afbeeldingen via een url en bijlagen uit de chat doen niet mee. Staat dit aan, dan loopt het verbruik mee met het aantal uploads; zie het AI-logboek.')),
                        ]),

                    Section::make(__('Tone-of-voice Brief'))
                        ->description(__('De Brief is de enige merk-context die bij elke AI-aanroep wordt meegegeven. AI genereert hem op basis van pages, artikelen en producten van deze site. Vernieuwt automatisch elke 30 dagen via de scheduler tenzij je een handmatige override hebt ingevuld.'))
                        ->schema([
                            Textarea::make("ai_tone_of_voice_brief_{$sid}")
                                ->label(__('Huidige Brief (gegenereerd door AI)'))
                                ->disabled()
                                ->dehydrated(false)
                                ->rows(20)
                                ->placeholder(__('Nog geen Brief gegenereerd. Klik bovenaan op "Vernieuw tone-of-voice Brief" om er een te genereren.'))
                                ->helperText(fn (): string => $this->resolveLastGeneratedLabel($sid)),
                            Textarea::make("ai_tone_of_voice_brief_manual_override_{$sid}")
                                ->label(__('Handmatige override (optioneel)'))
                                ->rows(20)
                                ->placeholder(__('Laat leeg om de gegenereerde Brief te gebruiken. Vul in om handmatig de toon vast te leggen of de gegenereerde versie bij te schaven.'))
                                ->helperText(__('Wanneer dit veld is ingevuld, wordt het gebruikt in plaats van de gegenereerde Brief. De scheduler ververst geen sites met een actieve override.')),
                            TextInput::make("ai_tone_of_voice_max_age_days_{$sid}")
                                ->label(__('Maximale ouderdom van de Brief (dagen)'))
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(365)
                                ->default(30)
                                ->helperText(__('Daily-scheduler ververst de Brief wanneer hij ouder is dan dit aantal dagen.')),
                        ]),

                    Section::make(__('Afbeelding generatie (Fal.ai)'))
                        ->description(__('Zodra hier een Fal.ai API sleutel staat, verschijnt er bij elk afbeelding-veld in de CMS een "Genereer met AI" knop. Met een referentieafbeelding wordt nano-banana/edit gebruikt, zonder referentie flux/dev.'))
                        ->schema([
                            TextInput::make("fal_api_key_{$sid}")
                                ->label(__('Fal.ai API sleutel'))
                                ->password()
                                ->revealable()
                                ->helperText(__('Je vindt je API sleutel op fal.ai → API Keys.'))
                                ->placeholder(__('fal_...')),
                        ]),
                ]);
        }

        $sections = [
            Tabs::make('Sites')->tabs($tabs),

            Section::make(__('Logboek en kosten'))
                ->description(__('Elke aanroep van Claude, OpenAI, Fal.ai en DeepL komt in het AI-logboek (Systeem, AI-logboek) met tokens, duur en geschatte kosten. De kosten komen uit de prijstabel in config/dashed-ai.php en zijn een schatting, niet de factuur van de provider.') . ' ' . __('Geldt voor alle sites.'))
                ->schema([
                    Toggle::make('ai_log_store_content')
                        ->label(__('Prompt en antwoord bewaren'))
                        ->helperText(__('Uit: alleen cijfers en context (provider, model, functie, gebruiker, tokens, kosten). Aan: ook de volledige tekst die naar de AI ging en terugkwam.')),
                    TextInput::make('ai_log_max_content_chars')
                        ->label(__('Prompt en antwoord inkorten boven (tekens)'))
                        ->numeric()
                        ->minValue(500)
                        ->default(20000),
                    TextInput::make('ai_usd_eur_rate')
                        ->label(__('Koers USD naar EUR'))
                        ->numeric()
                        ->step(0.0001)
                        ->minValue(0.01)
                        ->default(0.92)
                        ->helperText(__('De providers factureren in dollars; met deze koers toont het logboek het bedrag ook in euro.')),
                    TextInput::make('ai_monthly_budget_usd')
                        ->label(__('Maandbudget (USD)'))
                        ->numeric()
                        ->minValue(0)
                        ->placeholder(__('Leeg = geen bewaking'))
                        ->helperText(__('Bij 80% en bij 100% van dit bedrag gaat er één keer per maand een mail naar de beheerders (de factuurmeldingsadressen, anders alle superadmins). Aanroepen gaan gewoon door.')),
                ])
                ->columns(2),

            Section::make(__('Prijzen'))
                ->description(__('Overschrijf of vul de prijstabel aan voor een nieuw model of een prijswijziging. Prijzen in USD per miljoen tokens, of per eenheid (afbeelding, megapixel). Een rij geldt voor het model met exact deze naam en voor modellen die ermee beginnen; de langste naam wint. Zonder rij geldt de standaardtabel.') . ' ' . __('Geldt voor alle sites.'))
                ->schema([
                    Repeater::make('ai_pricing_overrides')
                        ->label(__('Prijsoverschrijvingen'))
                        ->addActionLabel(__('Prijs toevoegen'))
                        ->defaultItems(0)
                        ->columns(4)
                        ->schema([
                            Select::make('provider')
                                ->label(__('Provider'))
                                ->options(\Dashed\DashedAi\Models\AiLog::providerLabels())
                                ->required(),
                            TextInput::make('model')
                                ->label(__('Model'))
                                ->placeholder(__('claude-sonnet-5-5'))
                                ->required()
                                ->columnSpan(3),
                            TextInput::make('input')->label(__('Input per 1M'))->numeric(),
                            TextInput::make('output')->label(__('Output per 1M'))->numeric(),
                            TextInput::make('cache_read')->label(__('Cache lezen per 1M'))->numeric(),
                            TextInput::make('cache_write')->label(__('Cache schrijven per 1M'))->numeric(),
                            TextInput::make('per_unit')->label(__('Per eenheid'))->numeric(),
                            Select::make('unit')
                                ->label(__('Eenheid'))
                                ->options([
                                    'image' => __('Afbeelding'),
                                    'megapixel' => __('Megapixel'),
                                    'million_characters' => __('Miljoen tekens'),
                                    'unit' => __('Stuk'),
                                ]),
                        ]),
                ]),
        ];

        foreach ($manager->providers() as $provider) {
            $connected = $provider->isConnected();
            $capabilities = collect($provider->supportedCapabilities())
                ->map(fn (AiCapability $c) => $c->value)
                ->join(', ');

            $providerSchema = array_merge([
                TextEntry::make('connection_status_'.$provider->name())
                    ->label(__('Status'))
                    ->state($provider->label().' is '.($connected ? 'verbonden' : 'niet verbonden'))
                    ->badge()
                    ->color($connected ? 'success' : 'danger'),
                TextEntry::make('capabilities_'.$provider->name())
                    ->label(__('Ondersteunde capabilities'))
                    ->state($capabilities ?: '-'),
            ], $provider->settingsSchema());

            $sections[] = Section::make($provider->label())
                ->schema($providerSchema)
                ->columns(1);
        }

        return $schema->schema($sections)->statePath('data');
    }

    /**
     * Helper voor de helper-text op het Brief-veld: toont laatste-gegenereerd-op
     * + waarschuwing als de Brief verouderd is.
     */
    protected function resolveLastGeneratedLabel(?string $siteId = null): string
    {
        $generatedAt = Customsetting::get('ai_tone_of_voice_generated_at', $siteId);
        if (! $generatedAt) {
            return 'Nog niet gegenereerd.';
        }

        try {
            $when = \Carbon\Carbon::parse($generatedAt);
        } catch (\Throwable) {
            return 'Laatst gegenereerd op: ' . $generatedAt;
        }

        $maxAge = (int) (Customsetting::get('ai_tone_of_voice_max_age_days', $siteId, 30) ?: 30);
        $age = (int) $when->diffInDays(now());
        $stale = $age > $maxAge ? ' (verouderd, scheduler ververst zodra mogelijk)' : '';

        return 'Laatst gegenereerd op: ' . $when->format('d-m-Y H:i') . ' (' . $age . ' dagen geleden)' . $stale;
    }

    /**
     * Schrijft de instellingen weg. Per site: provider, alt-teksten, Fal.ai
     * en de Brief. Installatiebreed (alleen op de eerste site): logboek,
     * koers, prijzen en maandbudget. Apart van submit() zodat een test het
     * zonder Livewire kan aanroepen.
     */
    public static function store(array $formData): void
    {
        $manager = app(AiManager::class);
        $sites = Sites::getSites();
        $firstSiteId = $sites[0]['id'];

        Customsetting::set('ai_log_store_content', (bool) ($formData['ai_log_store_content'] ?? true), $firstSiteId);
        Customsetting::set('ai_log_max_content_chars', (int) ($formData['ai_log_max_content_chars'] ?? 20000), $firstSiteId);
        Customsetting::set('ai_usd_eur_rate', (string) ($formData['ai_usd_eur_rate'] ?? '0.92'), $firstSiteId);
        Customsetting::set('ai_pricing_overrides', array_values((array) ($formData['ai_pricing_overrides'] ?? [])), $firstSiteId);
        Customsetting::set('ai_monthly_budget_usd', ($formData['ai_monthly_budget_usd'] ?? null) !== null && $formData['ai_monthly_budget_usd'] !== '' ? (string) $formData['ai_monthly_budget_usd'] : null, $firstSiteId);

        foreach ($sites as $site) {
            $sid = $site['id'];

            Customsetting::set('ai_default_provider', $formData["ai_default_provider_{$sid}"] ?? null, $sid);
            Customsetting::set('create_alt_text_for_new_uploaded_images', $formData["create_alt_text_for_new_uploaded_images_{$sid}"] ?? false, $sid);
            Customsetting::set('fal_api_key', $formData["fal_api_key_{$sid}"] ?? null, $sid);
            Customsetting::set('ai_tone_of_voice_brief_manual_override', $formData["ai_tone_of_voice_brief_manual_override_{$sid}"] ?? null, $sid);
            Customsetting::set('ai_tone_of_voice_max_age_days', (int) ($formData["ai_tone_of_voice_max_age_days_{$sid}"] ?? 30), $sid);

            // De providerinstellingen (API-sleutels) blijven voor elke site gelijk.
            foreach ($manager->providers() as $provider) {
                foreach ($provider->settingsSchema() as $component) {
                    if (method_exists($component, 'getName')) {
                        $name = $component->getName();
                        Customsetting::set($name, $formData[$name] ?? null, $sid);
                    }
                }
            }
        }

        foreach ($manager->providers() as $provider) {
            cache()->forget('ai_connected_'.$provider->name());
        }
    }

    public function submit(): void
    {
        static::store($this->form->getState());

        Notification::make()
            ->title(__('AI instellingen opgeslagen'))
            ->success()
            ->send();

        redirect(AiSettingsPage::getUrl());
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('openAiLog')
                ->label(__('AI-logboek'))
                ->icon('heroicon-o-cpu-chip')
                ->color('gray')
                ->url(fn (): string => AiLogResource::getUrl()),
            Action::make('refreshToneOfVoiceBrief')
                ->label(__('Vernieuw tone-of-voice Brief'))
                ->icon('heroicon-o-arrow-path')
                ->color('primary')
                ->visible(fn () => Ai::hasProvider())
                ->requiresConfirmation()
                ->modalHeading(__('Tone-of-voice Brief opnieuw genereren'))
                ->modalDescription(__('AI analyseert pages, artikelen en producten van deze site en bouwt een complete tone-of-voice Brief volgens de 9-onderdelen-briefing. Bestaande gegenereerde Brief wordt overschreven; een handmatige override blijft staan.'))
                ->modalSubmitActionLabel(__('Vernieuw nu'))
                ->schema([static::siteSelect()])
                ->action(function (array $data): void {
                    GenerateToneOfVoiceBriefJob::dispatch((string) ($data['site'] ?? Sites::getFirstSite()['id']), auth()->id());

                    Notification::make()
                        ->title(__('Brief wordt op de achtergrond gegenereerd'))
                        ->body(__('Ververs deze pagina over een minuut om het resultaat te zien.'))
                        ->success()
                        ->send();
                }),

            Action::make('resetToneOfVoiceBrief')
                ->label(__('Reset Brief'))
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading(__('Tone-of-voice Brief resetten'))
                ->modalDescription(__('Verwijdert de gegenereerde Brief, de eventuele override en de bronnen-historie. AI-aanroepen lopen daarna zonder merk-context totdat je opnieuw genereert.'))
                ->modalSubmitActionLabel(__('Reset'))
                ->schema([static::siteSelect()])
                ->action(function (array $data): void {
                    foreach (Sites::getSites() as $site) {
                        if ((string) $site['id'] !== (string) ($data['site'] ?? $site['id'])) {
                            continue;
                        }

                        Customsetting::set('ai_tone_of_voice_brief', null, $site['id']);
                        Customsetting::set('ai_tone_of_voice_brief_manual_override', null, $site['id']);
                        Customsetting::set('ai_tone_of_voice_sources', null, $site['id']);
                        Customsetting::set('ai_tone_of_voice_generated_at', null, $site['id']);
                    }

                    Notification::make()
                        ->title(__('Brief gereset'))
                        ->success()
                        ->send();

                    redirect(AiSettingsPage::getUrl());
                }),

            Action::make('generateAltTextForAllImages')
                ->label(__('Genereer alt teksten voor alle afbeeldingen'))
                ->icon('heroicon-o-photo')
                ->color('primary')
                // Met een oudere dashed-files (zonder teksten per taal) is er niets te doen.
                ->visible(fn () => Ai::default(AiCapability::Vision) !== null && \Dashed\DashedAi\Media\MediaVision::available())
                ->schema([
                    TextEntry::make('info')
                        ->label('')
                        ->state(fn (): string => static::altTextBulkInfo()),
                    Toggle::make('overwriteExisting')
                        ->label(__('Overschrijf bestaande alt teksten'))
                        ->helperText(__('Er wordt vooraf niets gewist: een bestaande alt-tekst wordt pas vervangen als de AI voor die afbeelding en die taal een bruikbare tekst teruggeeft. Ook handgeschreven alt-teksten worden vervangen.'))
                        ->default(false),
                ])
                ->extraModalFooterActions(fn (Action $action): array => static::altTextGivenUpCount() > 0 ? [
                    $action->makeModalSubmitAction('retryGivenUp', arguments: ['retry' => true])
                        ->label(__('Opnieuw proberen (:count)', ['count' => static::altTextGivenUpCount()]))
                        ->color('gray'),
                ] : [])
                ->action(function ($data, array $arguments): void {
                    if (! Ai::default(AiCapability::Vision) || ! \Dashed\DashedAi\Media\MediaVision::available()) {
                        Notification::make()
                            ->title(__('Geen AI provider met vision capability beschikbaar'))
                            ->danger()
                            ->send();

                        return;
                    }

                    if ($arguments['retry'] ?? false) {
                        $count = static::retryGivenUpAltTexts();

                        Notification::make()
                            ->title(__('Voor :count afbeeldingen mag de AI het opnieuw proberen', ['count' => $count]))
                            ->body(__('Ze doen weer mee in de volgende ronde.'))
                            ->success()
                            ->send();

                        return;
                    }

                    $overwrite = (bool) ($data['overwriteExisting'] ?? false);
                    $preview = CreateAltTextsForAllMediaItems::preview($overwrite);

                    CreateAltTextsForAllMediaItems::dispatch($overwrite, auth()->id());

                    Notification::make()
                        ->title(__('Alt teksten worden gegenereerd'))
                        ->body(__('Deze ronde: :now afbeeldingen.', ['now' => $preview['now']]) . ($preview['remaining'] > 0 ? ' ' . __(':rest blijven over voor een volgende ronde.', ['rest' => $preview['remaining']]) : ''))
                        ->success()
                        ->send();
                }),

            Action::make('bulk_generate_meta')
                ->label(__('Genereer meta voor alle modellen'))
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->visible(fn () => Ai::hasProvider() && class_exists(BulkGenerateMetaJob::class))
                ->modalHeading(__('Meta genereren voor alle modellen'))
                ->modalDescription(__('AI genereert voor elk geselecteerd model een meta-titel en meta-omschrijving in elke taal. De feitelijke generatie loopt op de achtergrond, per record.'))
                ->modalSubmitActionLabel(__('Start genereren'))
                ->schema([
                    Toggle::make('overwrite')
                        ->label(__('Overschrijf bestaande meta titels/beschrijvingen'))
                        ->default(false),
                    Textarea::make('user_instruction')
                        ->label(__('Optionele instructie'))
                        ->placeholder(__('Bijv. nadruk op lokale SEO of een specifiek keyword.'))
                        ->rows(3),
                    Select::make('models')
                        ->label(__('Welke modellen'))
                        ->multiple()
                        ->options(function (): array {
                            try {
                                $registry = (array) cms()->builder('routeModels');
                            } catch (\Throwable) {
                                return [];
                            }

                            $options = [];
                            foreach ($registry as $key => $config) {
                                $label = $config['pluralName'] ?? $config['name'] ?? $key;
                                $options[$key] = (string) $label;
                            }

                            return $options;
                        })
                        ->default(function (): array {
                            try {
                                return array_keys((array) cms()->builder('routeModels'));
                            } catch (\Throwable) {
                                return [];
                            }
                        })
                        ->required(),
                ])
                ->action(function (array $data): void {
                    if (! class_exists(BulkGenerateMetaJob::class)) {
                        Notification::make()
                            ->title(__('dashed-marketing is niet geïnstalleerd'))
                            ->danger()
                            ->send();

                        return;
                    }

                    $models = array_values(array_filter((array) ($data['models'] ?? []), 'is_string'));
                    if ($models === []) {
                        Notification::make()
                            ->title(__('Kies minimaal één model'))
                            ->danger()
                            ->send();

                        return;
                    }

                    $instruction = ! empty($data['user_instruction']) ? (string) $data['user_instruction'] : null;
                    $overwrite = (bool) ($data['overwrite'] ?? false);

                    // Positioneel en niet als benoemd argument: een oudere
                    // dashed-marketing zonder $userId negeert het dan gewoon.
                    BulkGenerateMetaJob::dispatch($models, $instruction, $overwrite, auth()->id());

                    Notification::make()
                        ->title(__('Bulk meta-generatie gestart'))
                        ->body(__('De jobs worden op de achtergrond afgevuurd, per record. Houd de queue-monitor in de gaten.'))
                        ->success()
                        ->send();
                }),
        ];
    }

    /**
     * Kiest voor welke site een Brief-actie geldt.
     */
    protected static function siteSelect(): Select
    {
        return Select::make('site')
            ->label(__('Site'))
            ->options(collect(Sites::getSites())->mapWithKeys(fn ($site) => [(string) $site['id'] => $site['name']])->all())
            ->default((string) (rescue(fn () => Sites::getActive(), null, false) ?: Sites::getFirstSite()['id']))
            ->required();
    }

    /**
     * De tekst boven de knop: hoeveel er deze ronde gedaan worden en hoeveel
     * er overblijven, zonder en met overschrijven, en waar de AI het opgaf.
     */
    public static function altTextBulkInfo(): string
    {
        if (! \Dashed\DashedAi\Media\MediaVision::available()) {
            return '';
        }

        $max = CreateAltTextsForAllMediaItems::maxPerRun();
        $fill = CreateAltTextsForAllMediaItems::preview(false);
        $overwrite = CreateAltTextsForAllMediaItems::preview(true);
        $givenUp = static::altTextGivenUpCount();

        $rest = fn (int $remaining): string => $remaining > 0 ? ' ' . __(':rest blijven over voor een volgende ronde.', ['rest' => $remaining]) : '';

        $lines = [
            __('Elke afbeelding (jpg, png, webp) is één betaalde AI-aanroep, voor alle talen tegelijk. Per ronde hooguit :max. Bijlagen uit de chat en bij bestellingen gaan nooit naar de AI.', ['max' => $max]),
            __('Zonder overschrijven: deze ronde :now afbeeldingen die in minstens één taal geen alt-tekst hebben.', ['now' => $fill['now']]) . $rest($fill['remaining']),
            __('Met overschrijven: deze ronde :now afbeeldingen, ook die al een alt-tekst hebben.', ['now' => $overwrite['now']]) . $rest($overwrite['remaining'])
                . ($overwrite['resumed'] ? ' ' . __('Dit gaat verder waar de vorige ronde stopte.') : ''),
        ];

        if ($givenUp > 0) {
            $lines[] = __('Bij :count afbeeldingen kon de AI na drie pogingen geen alt-tekst maken; die doen niet meer mee tot je "Opnieuw proberen" kiest.', ['count' => $givenUp]);
        }

        return implode(' ', $lines);
    }

    public static function altTextGivenUpCount(): int
    {
        return \Dashed\DashedAi\Media\MediaVision::available()
            ? (int) rescue(fn () => CreateAltTextsForAllMediaItems::givenUpQuery()->count(), 0, false)
            : 0;
    }

    /** Zet de teller terug voor elke afbeelding waar de AI het opgaf. */
    public static function retryGivenUpAltTexts(): int
    {
        if (! \Dashed\DashedAi\Media\MediaVision::available()) {
            return 0;
        }

        $ids = CreateAltTextsForAllMediaItems::givenUpQuery()->limit(5000)->pluck('id')->all();

        return $ids === [] ? 0 : app(\Dashed\DashedFiles\Classes\MediaLibrary::class)->resetAltTries($ids);
    }
}
