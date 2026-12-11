# Changelog

All notable changes to `dashed-ai` will be documented in this file.

## v4.13.0 - 2026-12-11

### Changed
- Standaardprovider, alt-tekst bij uploads, Fal.ai-key en tone-of-voice-brief per site; budget, koers en logboekinstellingen blijven op de eerste site.

## v4.12.1 - 2026-12-01

- Voorbeeldtekst van het modelveld is vertaalbaar.

## v4.12.0 - 2026-11-25

### Changed
- De budgetmeldingen gaan naar de superadmins via de nieuwe vlag `is_superadmin` (vereist dashed-core ^4.124).

## v4.11.0 - 2026-11-16

### Added
- **AI-kosten per aanvraag.** Een logrij kan nu aan een model gekoppeld worden (`subject_type`/`subject_id`, `AiLog::subject()`, scope `forSubject()`), gegroepeerd worden met een `batch`-sleutel en als `estimated` (geschat) gemarkeerd worden. Migratie `add_subject_to_dashed__ai_logs_table` is idempotent.
- `AiLogger::within(['subject' => $model, 'purpose' => ..., 'batch' => ...], fn () => ...)`: elke AI-aanroep binnen de callback (ook `FalRequest::post()`) krijgt die context automatisch; binnenste frame wint, expliciete context gaat voor het frame.
- `AiLogger::record($provider, $kind, $data)` schrijft een afgeronde rij voor diensten buiten de providers (fal-wachtrij, Tripo, Places), met kosten via `AiPricing` als `cost_usd` ontbreekt en een optionele `created_at` voor nabeschrijving. `AiLogger::linkBatch($batch, $model)` koppelt eerder gelogde rijen alsnog.
- **Prijzen in het CMS.** Instellingen, AI, Prijzen: overschrijvingen per provider en model (`ai_pricing_overrides`) gaan voor op de config-tabel (exact, dan langste prefix). Prijzen toegevoegd voor claude-haiku-5-5, claude-sonnet-5-5, claude-opus-5-5 en fal-ai/nano-banana-pro/edit.
- AI-logboek: kolom "Gekoppeld aan", filter gekoppeld/niet gekoppeld en een badge "geschat".

## v4.10.0 - 2026-11-16

### Added
- Het taakcentrum (het tabje Bezig) toont nu alt-teksten en tags genereren, per item en in bulk, als één taak per reeks via `MediaTask`, en het opstellen van de tone-of-voice-briefing.
- Een job met een unieke lock die overgeslagen wordt telt mee als afgerond, zodat een reeks niet eeuwig op bezig blijft staan.
- Meta genereren voor alle modellen vanuit Instellingen, AI geeft de beheerder mee, zodat de taak bij hem in de lijst staat.

## v4.8.0 - 2026-10-21

### Changed
- **Tone-of-voice brief in de system-prompt in plaats van in het bericht.** `Ai::text()`, `Ai::json()` en `Ai::vision()` plakten de brief (al snel 2500 tokens) vóór elke prompt in het gebruikersbericht, waardoor hij nooit gecachet kon worden en bij elke losse aanroep (meta-titels, omschrijvingen) opnieuw volledig werd betaald. De brief gaat nu als optie `tone_of_voice` naar de provider, die hem via `AiProvider::systemPromptParts()` in het stabiele deel van de system-prompt zet (na de huisstijlregels, vóór de `system`-optie van de caller). Met een brief staat `cache` standaard aan; uitzetten kan met `['cache' => false]`. Providers met prompt caching (dashed-claude 4.6+) zetten het breakpoint na dat stabiele deel.
- `AiProvider::buildSystemPrompt()` bouwt de string nu uit `systemPromptParts()`; het resultaat voor providers zonder caching (OpenAI) is dezelfde tekst, met de brief erin.

## v4.7.0 - 2026-10-19

### Fixed
- **Tone-of-voice Brief zonder gekoppelde AI-provider.** De dagelijkse command dispatcht dan niets meer en de job stopt zonder exception. Een mislukte poging wordt niet langer dubbel gerapporteerd.

### Added
- **AI-logboek.** Elke aanroep van Claude, OpenAI, Fal.ai en DeepL komt in `dashed__ai_logs` (`AiLog`): provider, model, soort, functie (expliciet `purpose` in de opties, anders de aanroepende klasse), gebruiker, site, duur, tokens (ook cache), eenheden (afbeeldingen, megapixels, tekens), geschatte kosten in USD en de prompt en het antwoord. Scherm Systeem, AI-logboek (`AiLogResource`, recht `view_ai_log`) met filters, een somregel en een kostenwidget (vandaag, deze maand, vorige maand, aanroepen, budget). `AiLogger::begin()` / `AiCallLog` voor providers, `FalRequest::post()` voor fal.run.
- **Prijstabel** in `config/dashed-ai.php` onder `pricing`, in USD per miljoen tokens of per eenheid, gevonden op de langste prefix van de modelnaam; een onbekend model krijgt geen kosten (null) in plaats van nul.
- **Maandbudget.** Instelling bij Instellingen, AI: bij 80% en 100% van het bedrag gaat één keer per maand `AiBudgetAlertMail` naar de factuurmeldingsadressen, anders de superadmins. Aanroepen gaan door.
- **Instellingen** voor het logboek: prompt en antwoord bewaren (standaard aan), inkorten boven een aantal tekens (standaard 20.000) en de koers USD naar EUR voor de weergave.
- **Bewaartermijn** `ai_logs` (standaard 365 dagen) in het retentieregister.


## v4.2.0 - 2026-05-11

### Removed
- **Merkverhaal (`ai_brand_story`) en Schrijfstijl (`ai_writing_style`) zijn uit de AI-instellingen-pagina gehaald.** De tone-of-voice Brief is voortaan de enige merk-context die `AiManager` aan elke `Ai::text()`, `Ai::json()` en `Ai::vision()`-aanroep meegeeft. `AiProvider::buildSystemPrompt()` leest beide velden niet meer; bestaande `ai_brand_story`/`ai_writing_style`-records in de Customsetting-tabel worden genegeerd (data blijft staan voor wie het later wil archiveren).
- **`GenerateBrandContextJob` verwijderd** en de bijbehorende "Genereer merkverhaal & schrijfstijl"-header-action op de AI-instellingen-pagina is weg. De Brief vervangt deze flow volledig.
- **Toggle `ai_tone_of_voice_brief_enabled` geschrapt.** De Brief is altijd actief zodra hij gegenereerd of via override ingevuld is; `AiManager::resolveToneOfVoiceBrief()` checkt alleen nog op `manual_override` → gegenereerde Brief → `null`. Migratie-pad: sites zonder gegenereerde Brief krijgen geen merk-context tot ze "Vernieuw tone-of-voice Brief" hebben gedraaid (één keer dispatchen volstaat).

### Changed
- AI-instellingen-pagina herschreven: "Algemeen"-sectie bevat nog alleen `ai_default_provider` + auto-alt-text toggle. "Tone-of-voice Brief" sectie heeft Brief read-only + override-textarea + max-age. Header-actions: Vernieuw Brief, Reset Brief, Genereer alt-teksten.
- `DashedAiServiceProvider::registerSettingsDocs()` herschreven rondom de Brief; alle merkverhaal/schrijfstijl-secties, fields en tips zijn vervangen door Brief-uitleg.

## v4.1.2 - 2026-05-08

### Changed
- **Tone-of-voice Brief gemerged in AI-instellingen-pagina.** De standalone `AiToneOfVoiceSettingsPage` is verwijderd; alle Brief-functionaliteit zit nu in een sectie "Uitgebreide tone-of-voice Brief" op de bestaande `AiSettingsPage`. Eén plek voor merkverhaal + schrijfstijl + Brief.
- **Brief is nu opt-in via een toggle** (`ai_tone_of_voice_brief_enabled`, default `false`). `AiManager::resolveToneOfVoiceBrief()` returnt alleen een Brief wanneer de toggle aan staat, zodat bestaande sites met merkverhaal + schrijfstijl hun gedrag behouden bij update.
- AI-instellingen-pagina toont nu read-only de actuele Brief, een override-textarea, en een helper-text "Laatst gegenereerd op X (Y dagen geleden)". Twee header-actions: "Vernieuw tone-of-voice Brief" (dispatcht `GenerateToneOfVoiceBriefJob`) en "Reset Brief" (wist alle Brief-Customsettings).

## v4.1.0 - 2026-05-08

### Added
- AI Tone of Voice Brief: nieuwe pijplijn die per site automatisch een Tone of Voice Brief genereert op basis van het echte website-materiaal (paginas, artikelen, best-selling producten) en deze als context-prefix meegeeft aan elke `Ai::text()`, `Ai::json()` en `Ai::vision()` aanroep.
  - `Dashed\DashedAi\Services\ToneOfVoiceBriefGenerator` - bevat de hardcoded Phase 1 + Phase 2 briefing (9 onderdelen) en bouwt de meta-prompt + persisteert de Brief, bronnen en timestamp in `Customsetting`.
  - `Dashed\DashedAi\Jobs\GenerateToneOfVoiceBriefJob` - queueable wrapper rond de generator, met 3 tries en exponential backoff (60/300/900s).
  - `Dashed\DashedAi\Commands\RefreshToneOfVoiceBriefCommand` (`dashed:refresh-tone-of-voice-brief`) - daily scheduler-command die per site dispatcht zodra de Brief ouder is dan `ai_tone_of_voice_max_age_days`. Met `--force` worden de leeftijds- en override-check overgeslagen. Ingeschreven op `daily()->withoutOverlapping()`.
  - `Dashed\DashedAi\Filament\Pages\Settings\AiToneOfVoiceSettingsPage` - admin-pagina onder Instellingen met read-only Brief, override-veld, max-age slider en de header-actions "Vernieuw Brief nu" en "Reset Brief".
  - `AiManager::prependToneOfVoice()` - middleware die elke text/json/vision-prompt voorvoegt met de Brief. Override gaat voor de gegenereerde Brief, geen Brief geconfigureerd betekent geen prefix (backwards-compat). Caller kan dit uitschakelen met `['skip_tone_of_voice' => true]` (gebruikt door de generator zelf om recursie te voorkomen).

## v4.0.6 - 2026-04-27

### Added
- `AiProvider::buildSystemPrompt()` accepteert nu drie nieuwe options:
  - `disable_brand_rules` (bool) - bypass de globale Nederlandse brand-rules en merkverhaal/schrijfstijl. Voor technische Engelstalige prompts (zoals image-prompt-generatie) zodat het system-prompt niet vervuild wordt door schrijfstijl-instructies in de verkeerde taal.
  - `brand_story` (string) - override voor `Customsetting('ai_brand_story')` zodat consumers brand-context dynamisch per call kunnen meegeven.
  - `writing_style` (string) - idem voor `Customsetting('ai_writing_style')`.
