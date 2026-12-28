# Translations (i18n)

Symfony native translation with XLIFF files under `translations/`. No custom wrappers or registries.

## Domains

| Domain | Purpose | File pattern |
|---|---|---|
| `messages` | Generic UI (Save, Cancel, Yes, No) and cross-cutting entity labels (`label.hospital`, `field.gender`, …) | `messages+intl-icu.{en,de}.xlf` |
| `statistics` | Statistics UI, reports, explorer, benchmarking, case flow | `statistics+intl-icu.{en,de}.xlf` |
| `allocation` | Allocations, indications, hospitals, MCI, export | `allocation+intl-icu.{en,de}.xlf` |
| `import` | CSV import workflow | `import+intl-icu.{en,de}.xlf` |
| `user` | Auth, registration, settings, transactional emails | `user+intl-icu.{en,de}.xlf` |
| `content` | Public pages, blog, dashboard CMS content | `content+intl-icu.{en,de}.xlf` |
| `onboarding` | Participant onboarding checklist | `onboarding+intl-icu.{en,de}.xlf` |
| `feedback` | Feedback widget and notifications | `feedback+intl-icu.{en,de}.xlf` |
| `engagement` | Monthly submission reminders | `engagement+intl-icu.{en,de}.xlf` |
| `research` | Data extract requests (ADR 045) | `research+intl-icu.{en,de}.xlf` |
| `admin` | Custom admin dashboard (not EasyAdmin bundle defaults) | `admin+intl-icu.{en,de}.xlf` |
| `shared` | Cookies, locale switcher, global navigation links, shared email layout (`email.*`) | `shared+intl-icu.{en,de}.xlf` |
| `validators` | Validation messages | `validators.{en,de}.xlf` |
| `errors` | Error pages | `errors+intl-icu.{en,de}.xlf` |
| `security` | Login/security errors | `security.{en,de}.xlf` |

Bundle overrides (`EasyAdminBundle`, `ResetPasswordBundle`, `VerifyEmailBundle`) stay as-is.

A plugin brings its own texts in its own domain, named after the bundle (`EdVisit` in
`plugins/ed-visit/translations/EdVisit+intl-icu.{en,de}.xlf`). General labels and the labels of core data it takes
from the domains above, not as copies; a test of the plugin checks that every key it names exists in EN and DE
([ADR 057](../02-architecture/decisions/057-plugins-as-separate-packages.md)). Before you rename or remove a key of
the application, run the plugin tests.

## Recommended conventions

These rules reflect how the codebase is structured after the domain split. They prevent the most common profiler noise (wrong domain, entity names treated as keys, auto-generated English form labels).

### Where keys belong

1. Add keys to the **bounded-context domain** that owns the feature — not reflexively to `messages`.
2. Use `messages` only for **generic actions** (`action.save`, `action.cancel`) and **cross-cutting entity labels** reused in allocation lists, export, explore, and admin (`label.department`, `field.urgency`, `label.all_indications`).
3. Use **feature-specific prefixes** inside a domain (`stats.*` in `statistics`, `flash.indication.*` in `allocation`, `onboarding.steps.*` in `onboarding`).
4. Add **EN and DE in the same change**; run `make lint-trans` before pushing.

### Always pass the domain explicitly

| Layer | Pattern |
|---|---|
| PHP | `$this->translator->trans('key', [], 'statistics', $locale)` |
| Twig | `{{ 'key'|trans({}, 'statistics') }}` |
| Forms | `'translation_domain' => 'allocation'` on the form type or field |
| Flash | `new TranslatableMessage('flash…', domain: 'allocation')`; with a link to the next step `LinkedFlashMessage` |
| DTOs (deferred) | `public TranslatableMessage $label` → `{{ dto.label|trans }}` in Twig |

Implicit domains (Symfony default `messages`) are only acceptable for truly generic keys. After the split, most missing-translation reports come from **forgotten domain arguments**.

### Forms

1. Set `translation_domain` to the domain where the **field labels and placeholders** live.
2. Set **`choice_translation_domain => false`** on every `ChoiceType` whose labels are **entity names**, **reference-data terms**, or **already translated in PHP** (e.g. indication names, department names, hospital names, SK urgency labels). This option is **not inherited** from the parent form — set it per choice field or use `PreTranslatedChoiceType`.
3. Provide **explicit `label` keys** for all fields; Symfony otherwise humanises property names (`dateFrom` → “Date from”, `isCPR` → “Is c p r”).
4. When label and help text live in **different domains**, use `TranslatableMessage` per option:

```php
use Symfony\Component\Translation\TranslatableMessage;

->add('includeIndicationRaw', CheckboxType::class, [
    'label' => new TranslatableMessage('field.includeIndicationRaw', domain: 'messages'),
    'help' => new TranslatableMessage('help.export.include_indication_raw', domain: 'allocation'),
])
```

5. For enum choices with translatable labels (e.g. `hospital.tier.*`), set `choice_translation_domain` to the domain that **owns the enum keys** (`allocation`), not `false`.

### Twig components and breadcrumbs

- Breadcrumb labels are either a translatable object or plain text (#1141). Pass a translation key with Symfony's `t()` function and its domain: `{ label: t('title.state.list', {}, 'allocation'), path: … }`. Pass names and other text that is not a key (hospital names, dates, an already translated heading) as a plain string: `{ label: hospital.name }`. The component translates `t()` labels with their own parameters and domain and prints strings as they are; it never guesses whether a string is a key. In PHP, use `new TranslatableMessage('key', [], 'domain')`.
- Accordion section titles in templates: translate in Twig with an explicit domain rather than relying on the form’s `translation_domain`.

### Numbers

Numbers shown to people follow the reader's locale: DE `1.234` / `15,9%`, EN `1,234` / `15.9%` (#1242, #1608, #2003).
Only the separators change; digits and rounding stay the same.

- **Twig:** `value|format_number({fraction_digit: 1, rounding_mode: 'halfup'})`. Without `rounding_mode: 'halfup'`,
  `NumberFormatter` rounds half-even and `2,45` would become `2,4`. Use `max_fraction_digit` only where trailing zeros
  are dropped on purpose.
- **PHP** (pre-built texts, labels in view models): `App\Shared\Application\Locale\LocaleNumberFormat::decimal()` /
  `::percent()` with the locale of the request or translator.
- `format_number` prints a value that rounds to zero from below as `-0,0`. For signed differences, round first:
  `(delta|round(1) + 0)|format_number(…)`; `LocaleNumberFormat` handles this itself.
- `format_number(null)` raises a deprecation; guard nullable values (`x is null ? '—' : …` or `(x ?? 0)`).
- Do not use `number_format(…, ',', '.')` for text people read. Machine-readable values (data attributes, chart
  data, CSV exports) keep a fixed format such as `number_format(x, 6, '.', '')`.

Notifications store their translation parameters raw, because the text is rendered later for each reader in the
reader's locale (inbox, toasts, email). Use `{count, number}` and `{date, date, ::yMMMd}` (Unix timestamp) in the
texts; never store a formatted number or date. A type whose values ICU cannot format (byte sizes) formats them in
`AppNotification::displayParameters()` ([extension-points.md](../02-architecture/extension-points.md#notification-types), #2742).

### Request locale

`LocaleResolver` picks the locale of a request in this order (`LocaleResolverTest`):

1. the locale stored in the signed-in user's account (`User::$locale`, set in the account settings or by the language
   switch while signed in),
2. the `APP_LOCALE` cookie (written by the language switch, for guests and signed-in users),
3. `Accept-Language` (German for any `de*` tag), otherwise English.

`LocaleRequestSubscriber` applies it in two steps: before Symfony's locale listeners it resolves the cookie and
`Accept-Language`; right after the firewall, which loads the signed-in user from the session, it applies the stored
account locale and switches the translator with it (#2443). So the account locale also holds on a new browser without
the cookie. Code without a request (e-mails, notifications, the feedback reply) uses the account locale directly
(`LocaleResolver::resolveForUser()` or `User::getLocale()`).

### Do not translate (domain terms)

These are **displayed as-is** — never run them through the translator:

| Kind | Examples | How |
|---|---|---|
| Entity / reference names from DB | Indication names, departments, occasions, infections | `choice_translation_domain => false` |
| Hospital names | `Kiel Klinikum` | `choice_translation_domain => false` |
| Product / format names | IVENA, CSV, PNG | Keys or plain text; see [glossary-i18n-de.md](../06-reference/glossary-i18n-de.md) |

UI **labels for** these concepts (`label.indication`, `field.urgency`) are translated; the **values** in dropdowns are not.

### Testing

For critical pages, add a functional test that enables the profiler and asserts no missing translations:

```php
use App\Tests\Support\Translation\AssertsNoMissingTranslations;

final class MyControllerTest extends WebTestCase
{
    use AssertsNoMissingTranslations;

    public function testPageHasNoMissingTranslationsInGerman(): void
    {
        $client = self::createClient();
        $client->enableProfiler();
        $client->request('GET', '/my-route', server: ['HTTP_Accept-Language' => 'de-DE,de;q=0.9']);

        self::assertResponseIsSuccessful();
        $this->assertNoMissingTranslations($client->getProfile());
    }
}
```

## Domain decision matrix

Use this table when adding a new key. When in doubt, prefer the **feature domain** over `messages`.

| If the key relates to… | Domain | Typical prefixes / examples |
|---|---|---|
| Statistics, explorer, benchmarking, case flow, KPIs | `statistics` | `stats.*`, `statistics.*` |
| Allocations, hospitals (participant UI), indications, MCI, export | `allocation` | `flash.indication.*`, `help.export.*`, `allocations.field.*`, `hospital.tier.*`, `hospital.location.*`, `title.allocation.*`, `title.hospital*` |
| CSV import, import status, import admin | `import` | `flash.import.*`, `title.import.*`, `label.import.*` |
| Import upload validation (Symfony Validator) | `validators` | `validation.import.excel_rejected`, `validation.import.file_extensions`, `validation.import.file_mime_types` |
| Login, registration, password, settings, user emails | `user` | `flash.user.*`, `title.settings*`, `email.*` (user context) |
| Blog, public pages, dashboard CMS snippets | `content` | `blog.*`, `dashboard.*`, `public.*`, `title.blog` |
| Onboarding checklist | `onboarding` | `onboarding.steps.*` |
| Feedback widget | `feedback` | `feedback.*` |
| Monthly submission reminders | `engagement` | `monthly_reminder.*`, `engagement.*` |
| Custom admin dashboard (non–EasyAdmin) | `admin` | `kpi.*`, `admin.*` |
| Cookies, locale switcher, global nav links, shared email layout | `shared` | `cookie.*`, `locale.*`, `link.*`, `menu.*`, `email.*` |
| Validation messages (Symfony Validator) | `validators` | constraint messages |
| HTTP error pages | `errors` | `error.*` |
| Authentication / security errors | `security` | Symfony Security catalogue |
| Generic actions, shared entity labels used in many modules | `messages` | `action.*`, `label.hospital`, `label.department`, `field.gender`, `label.all_*` |

### Mixed-domain screens (common cases)

| Screen / element | Label domain | Value / help domain | Notes |
|---|---|---|---|
| Export form | `messages` (field labels) | `allocation` (help texts) | Use `TranslatableMessage` for mixed fields |
| Export clinical checkboxes | `allocation` | — | `allocations.field.isVentilated`, etc. |
| Export CSV column headers | `messages` / `allocation` | — | Reuse UI field/label keys; CSV-only keys under `export.column.*` (`allocation`). Request locale via `RequestStack`. |
| Export CSV cell values | `messages` (gender, transport) / `allocation` (booleans) | — | SK labels and entity names stay untranslated; bools use `export.boolean.true`/`false` (`True`/`False`, `Wahr`/`Falsch`) |
| Export period accordion title | `import` | — | `label.export.period` |
| Export clinical accordion title | `statistics` | — | `stats.analysis_explorer.dimension_group.clinical_care` |
| Hospital edit enums (tier, location, size) | `allocation` | — | `choice_translation_domain => 'allocation'` |
| Hospital edit relations (state, dispatch area) | — | — | Entity names: `choice_translation_domain => false` |
| Allocation list filter drawer | `messages` / `statistics` | — | Entity option **values** rendered as `{{ entity.name }}` in Twig, not via form translator |
| Breadcrumbs | domain inside `t()` | — | `{ label: t('title.blog', {}, 'content') }`; plain hospital names as plain strings |

### Prefix → domain quick reference

| Key starts with… | Domain |
|---|---|
| `stats.` / `statistics.` | `statistics` |
| `flash.indication.` / `help.export.` / `export.column.` / `export.boolean.` / `allocations.field.` / `hospital.tier.` / `hospital.location.` / `hospital.size.` | `allocation` |
| `flash.import.` / `title.import.` | `import` |
| `onboarding.` | `onboarding` |
| `feedback.` | `feedback` |
| `monthly_reminder.` / `engagement.` | `engagement` |
| `kpi.` / `admin.` (custom dashboard) | `admin` |
| `cookie.` / `locale.` / `link.` / `menu.` | `shared` |
| `blog.` / `dashboard.` / `public.` / `title.blog` | `content` |
| `action.` / `label.` / `field.` / `help.` (cross-cutting) | `messages` (unless feature-specific help, e.g. `help.export.*` → `allocation`) |
| `error.` (pages) | `errors` |

When a prefix could belong to two domains, choose the domain of the **controller / template / form type** that renders it.

## Rules for new translations

1. Add keys to the **bounded-context domain** that owns the feature (see matrix above).
2. Use `messages` only for generic actions and labels shared across multiple contexts.
3. Always pass the domain explicitly in PHP, Twig, and forms.
4. Use `TranslatableMessage` when a DTO or flash carries a key for deferred rendering in Twig.
5. Add EN and DE in the same change; run `make lint-trans` before pushing. Search for a key before you add it: a
   second unit with the same key silently replaces the first one. `make lint-trans-keys` (part of `make lint`) fails
   when a file defines a key twice (#2671).
6. German texts name the people who administer the platform with the gender colon: "Administrator:in",
   "ein:e Administrator:in", "Administrator:innen". Do not write "die Administration" for them; that word is
   only the name of the area (for example the notification category). The names of the other roles follow the same
   rule ("Teilnehmer:in", "Benutzer:in"); running text and compounds about them are not gendered yet. Every place that
   shows a role takes its name from `label.user.badge.*` in the domain `user` (#3081); a plugin names its own roles.
7. German texts name the owner of a hospital (the hospital's `owner`) neutrally (#1764): in running text
   "die verantwortliche Person", adapted grammatically ("die verantwortliche
   Person des Krankenhauses", "der bisherigen verantwortlichen Person"); in short labels, badges and filter
   names "Verantwortlich" ("Alle Verantwortlichen" for the plural). The ownership itself is "die Verantwortung für
   das Krankenhaus" ("Verantwortung übertragen", #2182). Do not write "Inhaber", "Eigentümer", "Eigentümerschaft",
   "Besitzer" or their gendered pairs for this role. In texts about hospitals and their access, do not
   use "verantwortlich" for other roles or tasks, so the badge stays unambiguous; write "zuständig" instead
   ("Zuständig für die Datenlieferung", #2184). The research area keeps its own "verantwortliche Personen" of a project.
8. German texts address the reader formally with "Sie", "Ihr", "Ihnen", in the public pages as well as in
   the admin area: "Wählen Sie eine Rangliste", "Ihr Profil", "Bitte versuchen Sie es erneut." Never use "du",
   "dich", "dein…" or informal imperatives such as "Wähle" or "Prüfe". Short instructions may use the
   infinitive instead ("Bitte erneut versuchen."). `make lint-trans-address` (part of `make lint`) fails on
   informal pronouns in `*.de.xlf`; informal imperatives without a pronoun are not detected, so check them
   in review.
9. German texts say "Krankenhaus" / "Krankenhäuser", as the main navigation does ("Meine Krankenhäuser"), also in
   compounds ("Zielkrankenhaus", "Krankenhauszuordnung", "Krankenhausleitung", "krankenhausweit"), in the admin area
   and in the data preparation tool (#1991, #2183). Do not write "Klinik" / "Kliniken" for a hospital. Exceptions: the
   research area keeps "Kliniken" on purpose, and names and imported data stay as they are ("Klinikum Musterstadt",
   IVENA catalogue texts, column names of exports). "klinisch" is a different word and stays.

## Usage examples

### PHP

```php
$this->translator->trans('stats.filter.period.all', [], 'statistics', $locale);
```

### Twig

```twig
{{ 'stats.data_quality.title'|trans({}, 'statistics') }}
```

### Forms

```php
'translation_domain' => 'allocation',
'choice_translation_domain' => false, // per ChoiceType when labels are entity names
```

### Flash messages

```php
use Symfony\Component\Translation\TranslatableMessage;

$this->addFlash('success', new TranslatableMessage('flash.indication.review.approved', domain: 'allocation'));
```

### DTOs (deferred rendering)

```php
public TranslatableMessage $label,
```

```twig
{{ card.label|trans }}
```

## Workflow

```bash
make trans-all    # extract all domains (EN)
make trans-de-all # scaffold missing DE units
make lint-trans   # lint EN + DE catalogues
```

See also [glossary-i18n-de.md](../06-reference/glossary-i18n-de.md) for EN↔DE terminology and [../03-development/testing.md](../03-development/testing.md) for CI checks.
