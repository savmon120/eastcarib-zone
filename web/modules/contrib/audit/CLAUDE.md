# CLAUDE.md

Instructions for AI agents working on the **audit** module codebase.

For user-facing documentation (installation, configuration, usage, submodule
descriptions), see `README.md`.

## Quick Commands

```bash
# Enable module and submodules
drush en audit audit_all

# Clear cache after code changes
drush cr

# Run code quality checks on this module
drush audit:run phpcs --filter="module:audit" --format=json
drush audit:run phpstan --filter="module:audit" --format=json
drush audit:run twig --filter="module:audit" --format=json

# Run external tools directly
phpcs --standard=Drupal,DrupalPractice web/modules/custom/audit
phpstan analyse web/modules/custom/audit

# Run unit tests
./vendor/bin/phpunit --configuration web/modules/custom/audit/phpunit.xml.dist --testsuite unit --no-progress

# List available analyzers
drush audit --format=json

# Run a specific analyzer
drush audit:run status --format=json

# Filter findings
drush audit:run security --filter="severity:error,category:security"
drush audit:run phpstan --filter="module:audit"

# Discover available filter values
drush audit:filters security --format=json
```

## Architecture

```
audit/
├── audit.info.yml
├── audit.module                          # #[LegacyHook] shims only; hooks live in src/Hook
├── audit.services.yml
├── audit.routing.yml
├── audit.permissions.yml
├── audit.links.menu.yml                  # Menu entry under Reports
├── audit.links.task.yml                  # Primary tabs (Overview, Settings)
├── audit.install                         # Update hooks + hook_uninstall
├── config/
│   ├── install/audit.settings.yml        # Default config values
│   └── schema/audit.schema.yml           # Config schema definition
├── src/
│   ├── AuditAnalyzerInterface.php
│   ├── AuditAnalyzerBase.php             # Base class all analyzers extend
│   ├── AuditAnalyzerPluginManager.php    # Plugin manager for AuditAnalyzer type
│   ├── Attribute/AuditAnalyzer.php       # PHP 8 Attribute for plugin discovery
│   ├── Controller/AuditResultsController.php
│   ├── Console/AuditCommandHandler.php   # CLI logic shared by both front-ends
│   ├── Command/                          # dr commands (Drupal 11.4+): audit:list, audit:run, audit:filters
│   ├── Drush/Commands/AuditCommands.php  # Drush 12/13 front-end
│   ├── Form/AuditSettingsForm.php        # Centralized settings (DruScan + General + Submodules)
│   ├── Hook/                             # AuditHooks, AuditThemeHooks
│   ├── Twig/AuditTwigExtension.php       # audit_score_color(), audit_score_opacity()
│   ├── Plugin/
│   │   ├── Derivative/AuditAnalyzerLocalTasks.php  # Dynamic secondary tabs per analyzer
│   │   └── QueueWorker/
│   │       ├── AuditProcessor.php                  # Runs analyzers via cron (60s budget)
│   │       └── AuditDruscanSync.php                # Sends data to DruScan API (30s budget)
│   └── Service/
│       ├── AuditRunner.php               # Executes analyzers and saves scores
│       ├── AuditScoreStorage.php         # Stores scores in State API
│       ├── AuditComponentBuilder.php     # UI component builder for render arrays
│       ├── DruscanClient.php             # DruScan API client
│       └── DruscanClientInterface.php
├── css/audit-admin.css
├── js/audit-filters.js                   # Client-side faceted filtering
├── templates/                            # Twig templates for UI components
└── modules/                              # 29 submodules
    ├── audit_all/                        # Meta-module: enables all 20 production audits
    ├── audit_blocks/
    ├── audit_cache/
    ├── audit_config_checks/              # Declared config expectations, summary block
    ├── audit_complexity/                 # [DEV ONLY] Requires phploc
    ├── audit_cron/
    ├── audit_database/
    ├── audit_deprecations/               # [DEV ONLY] Requires phpstan; rector optional
    ├── audit_duplication/                # [DEV ONLY] Requires jscpd
    ├── audit_entity/
    ├── audit_fields/
    ├── audit_health_check/               # /audit/health endpoint for monitors
    ├── audit_i18n/
    ├── audit_images/
    ├── audit_menu/
    ├── audit_modules/
    ├── audit_performance/
    ├── audit_phpcs/                      # [DEV ONLY] Requires phpcs
    ├── audit_phpstan/                    # [DEV ONLY] Requires phpstan
    ├── audit_testing/                    # [DEV ONLY] Test structure analysis, no execution
    ├── audit_search_api/                 # Requires search_api contrib module
    ├── audit_security/
    ├── audit_seo/
    ├── audit_status/
    ├── audit_twig/
    ├── audit_updates/
    ├── audit_url/
    ├── audit_views/
    └── audit_watchdog/
```

## How It Works

### Data Flow

1. **User visits detail page** (`/admin/reports/audit/{analyzer_id}`)
2. **Controller** calls `AuditRunner::runAnalyzer()`
3. **Analyzer** executes `analyze()` method in real-time
4. **Results** are returned as a structured array (never saved to files)
5. **Score only** is saved to State API via `AuditScoreStorage`
6. **UI** renders results immediately using `buildDetailedResults()`
7. **If DruScan is enabled**, scores are sent to the DruScan API

### Background Processing (Cron)

`hook_cron()` queues all enabled analyzers into the `audit_processor` queue
and a separate DruScan sync item into the `audit_druscan_sync` queue.

Two separate queue workers:
- **`AuditProcessor`** (60s budget): Runs each analyzer sequentially, then
  recalculates the Project Score.
- **`AuditDruscanSync`** (30s budget): Sends scores to DruScan API. Isolated
  from processing so network failures don't block audit calculations.

### The `_files` Structure

The `_files` key in analyzer results is **NOT for file storage**. It's an
internal structure to organize results by section:

```php
return [
  '_files' => [
    'section1' => ['summary' => [...], 'results' => [...]],
    'section2' => ['summary' => [...], 'results' => [...]],
  ],
  'score' => ['factors' => [...]],
];
```

`getAuditChecks()` maps sections to their data via the `file_key` property.

### What Gets Stored

Only **scores** are persisted (in State API):
- Individual analyzer scores with factors
- Project score (weighted average of all analyzers)
- Timestamps for last run

Results are **regenerated on each page view**.

## Services

| Service | Class | Purpose |
|---------|-------|---------|
| `plugin.manager.audit_analyzer` | `AuditAnalyzerPluginManager` | Discovers and manages analyzer plugins |
| `audit.runner` | `AuditRunner` | Executes analyzers and saves scores |
| `audit.score_storage` | `AuditScoreStorage` | Stores scores in State API |
| `audit.component_builder` | `AuditComponentBuilder` | UI component builder for render arrays |
| `audit.druscan_client` | `DruscanClient` | DruScan API client for sending audit data |
| `logger.channel.audit` | (core) | Logging channel |

## Routes and Permissions

| Route | Path | Permission |
|-------|------|------------|
| `audit.reports` | `/admin/reports/audit` | `view audit results` |
| `audit.settings` | `/admin/reports/audit/settings` | `administer audit configuration` |
| `audit.reports.detail` | `/admin/reports/audit/{analyzer_id}` | `view audit results` |
| `audit.run_all` | `/admin/reports/audit/run-all` | `view audit results` |

## DruScan API Details

### Configuration Keys

The config keys use `api_key` naming (not `token`):

```php
// In settings.php
$config['audit.settings']['druscan']['project_api_key'] = 'your-project-api-key';
$config['audit.settings']['druscan']['environment_api_key'] = 'your-environment-api-key';
```

Config object: `audit.settings`, under the `druscan` mapping:
- `enabled` (boolean)
- `project_api_key` (string)
- `environment_api_key` (string)

### API Headers

```
Content-Type: application/json
X-Project-Api-Key: {project_api_key}
X-Environment-Api-Key: {environment_api_key}
X-Forwarded-Proto: https  (added when API URL is HTTPS)
```

### Key Classes

- `DruscanClientInterface` - Contract for the API client
- `DruscanClient` - Implementation: `buildPayload()` + `sendData()`
- `AuditSettingsForm::testDruscanConnection()` - AJAX connection test

## Creating a New Analyzer Plugin

### Step 1: Create submodule

Create `modules/audit_example/audit_example.info.yml`:

```yaml
name: 'Audit: Example'
type: module
description: 'Description of what this audits.'
package: Audit
core_version_requirement: ^10.3 || ^11 || ^12
dependencies:
  - audit:audit
configure: audit.settings
```

### Step 2: Create the plugin class

Create `modules/audit_example/src/Plugin/AuditAnalyzer/ExampleAnalyzer.php`:

```php
<?php

declare(strict_types=1);

namespace Drupal\audit_example\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

#[AuditAnalyzer(
  id: 'example',
  label: new TranslatableMarkup('Example Analyzer'),
  description: new TranslatableMarkup('Description of what this analyzes.'),
  menu_title: new TranslatableMarkup('Example'),
  weight: 3,
)]
class ExampleAnalyzer extends AuditAnalyzerBase {

  protected const SCORE_WEIGHTS = [
    'factor1' => 60,
    'factor2' => 40,
  ];

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $results = [];
    $results[] = $this->createResultItem(
      'warning',           // 'error', 'warning', or 'notice'
      'EXAMPLE_CODE',      // Unique code for this type of issue
      'Example message',   // Human-readable message
      ['key' => 'value']   // Additional details
    );

    return [
      '_files' => [
        'section1' => $this->createResult($results, $errors, $warnings, $notices),
        'section2' => $this->createResult([], 0, 0, 0),
      ],
      'score' => [
        'factors' => [
          'factor1' => [
            'score' => 85,
            'weight' => self::SCORE_WEIGHTS['factor1'],
            'label' => 'Factor 1',
            'description' => 'Description of factor 1',
          ],
          'factor2' => [
            'score' => 100,
            'weight' => self::SCORE_WEIGHTS['factor2'],
            'label' => 'Factor 2',
            'description' => 'All good',
          ],
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'section1' => [
        'label' => $this->t('Section 1'),
        'description' => $this->t('Description.'),
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['factor1'],
        'file_key' => 'section1',
        'score_factor_key' => 'factor1',
      ],
      'section2' => [
        'label' => $this->t('Section 2 (Informational)'),
        'description' => $this->t('Informational only.'),
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'section2',
        'score_factor_key' => NULL,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];

    return match ($check_id) {
      'section1' => $this->buildSection1Content($files),
      'section2' => $this->buildSection2Content($files),
      default => [],
    };
  }

  protected function buildSection1Content(array $files): array {
    $sectionData = $files['section1'] ?? [];

    // Sections that affect score use buildIssueListFromResults.
    return $this->ui->buildIssueListFromResults(
      $sectionData['results'] ?? [],
      'Success message when no issues.',
      function (array $item, $ui): array {
        $details = $item['details'] ?? [];
        return [
          'severity' => $ui->normalizeSeverity($item['severity'] ?? 'warning'),
          'code' => $item['code'] ?? 'CODE',
          'file' => $details['identifier'] ?? '',  // Shown in header
          'label' => $item['message'] ?? '',       // Shown on expand
          'description' => ['#markup' => '<p>Fix instructions...</p>'],
          'tags' => ['performance', 'cache'],      // Required for filtering
        ];
      }
    );
  }

  protected function buildSection2Content(array $files): array {
    // Informational sections (affects_score: FALSE) use tables.
    $headers = [
      $this->ui->header('Column 1'),
      $this->ui->header('Column 2'),
    ];
    $rows = [
      $this->ui->row([
        $this->ui->cell('Value 1'),
        $this->ui->cell('Value 2'),
      ]),
    ];
    return $this->ui->table($headers, $rows);
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    // Return empty array if this analyzer has no settings.
    return [
      'my_option' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Enable option'),
        '#default_value' => $config['my_option'] ?? FALSE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function processConfigurationValue(string $key, mixed $value): mixed {
    // Transform form values before saving to config if needed.
    // Return NULL to skip saving this key (e.g., informational elements).
    return $value;
  }

  /**
   * {@inheritdoc}
   */
  public function checkRequirements(): array {
    $warnings = [];
    if (!file_exists('/path/to/required/tool')) {
      $warnings[] = (string) $this->t('Tool not installed');
    }
    return $warnings;
  }

}
```

### Step 3: Add submodule config (optional)

If the analyzer has configurable settings, create:

- `modules/audit_example/config/install/audit_example.settings.yml` - defaults
- `modules/audit_example/config/schema/audit_example.schema.yml` - schema

The settings form in the base module automatically picks up the analyzer's
`buildConfigurationForm()` output and saves values to `audit_example.settings`.

### Plugin Interface Methods

| Method | Required | Purpose |
|--------|----------|---------|
| `analyze()` | Yes | Executes analysis, returns `_files` + `score` structure |
| `getAuditChecks()` | Yes | Defines check sections for the detail page |
| `buildCheckContent()` | Yes | Builds render array for a specific section |
| `buildDetailedResults()` | No | Full detail page (base class handles this) |
| `buildConfigurationForm()` | No | Form elements for settings page. Return `[]` for no settings |
| `processConfigurationValue()` | No | Transform form values before saving |
| `checkRequirements()` | No | Validate external tool availability, return warning strings |
| `label()` | No | Returns plugin label (from attribute) |
| `description()` | No | Returns plugin description (from attribute) |

## UI Components (AuditComponentBuilder)

The `$this->ui` property in analyzers provides:

### Faceted Issue Lists (for sections that affect score)
- `buildIssueListFromResults($results, $successMessage, $callback)` - Faceted items with severity/tag filters

### Tables (for informational sections)
- `table($headers, $rows, $options)` - Render a table
- `header($label, $align)` - Header cell
- `row($cells, $severity)` - Table row (optional severity highlights the row)
- `cell($content, $options)` - Table cell
- `itemName($label, $machineName)` - Label with machine name displayed below

### Messages
- `message($text, $type)` - Status message (`success`, `warning`, `error`, `info`)

### Scores
- `score($value, $label, $size)` - Lighthouse-style score circle

## Module/Theme Filtering in Code-Analysis Analyzers

Analyzers that work with file paths (`phpstan`, `phpcs`, `deprecations`, `twig`,
`testing`, `complexity`) automatically detect the module/theme from each file path.

### Base Class Helpers

- `extractModuleOrThemeFromPath($path)` - Returns machine name from file path
- `extractModuleTypeFromPath($path)` - Returns `custom`, `contrib`, or `''`
- `buildModuleCustomData($path)` - Returns `['module' => 'name', 'module_type' => 'custom']`

### Path Pattern Detection

| Path pattern | Machine name | Type |
|-------------|-------------|------|
| `modules/custom/<name>/...` | `<name>` | `custom` |
| `modules/contrib/<name>/...` | `<name>` | `contrib` |
| `themes/custom/<name>/...` | `<name>` | `custom` |
| `themes/contrib/<name>/...` | `<name>` | `contrib` |
| `modules/<name>/...` | `<name>` | (empty) |
| `themes/<name>/...` | `<name>` | (empty) |

In the web UI, faceted filters show labels like `audit [custom]`. In Drush,
filter by machine name: `--filter="module:audit"`.

## Development Guidelines

- All code, comments, and user-facing text: **English**.
- Follow Drupal coding standards: `Drupal` + `DrupalPractice`.
- `declare(strict_types=1);` in every PHP file.
- Use PHP 8 **Attributes** for plugins (not Annotations).
- Implement `ContainerFactoryPluginInterface` for dependency injection.
- Sections with `affects_score: TRUE` → use `buildIssueListFromResults()`.
- Sections with `affects_score: FALSE` → use tables.
- Always include `tags` in faceted items for filtering.
- Use `checkRequirements()` to validate external tools.
- DruScan API keys: use `project_api_key` / `environment_api_key` (not `token`).
- Config keys should be stored in `settings.php`, not exported config.
- 2-space indentation (Drupal standard).
- No debug code: `dpm()`, `kint()`, `var_dump()`, `console.log()`.
