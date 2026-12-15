<?php

declare(strict_types=1);

namespace Drupal\audit_twig\Plugin\AuditAnalyzer;

use Drupal\audit\Attribute\AuditAnalyzer;
use Drupal\audit\AuditAnalyzerBase;
use Drupal\audit\StaticAnalysis\CodeContextTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Analyzes Twig templates for performance issues and best practices.
 */
#[AuditAnalyzer(
  id: 'twig',
  label: new TranslatableMarkup('Twig Templates Audit'),
  description: new TranslatableMarkup('Analyzes Twig templates for cache bubbling issues, unused fields, anti-patterns, and theme suggestions.'),
  menu_title: new TranslatableMarkup('Twig Templates'),
  output_directory: 'twig',
  weight: 2,
)]
class TwigAnalyzer extends AuditAnalyzerBase {

  use CodeContextTrait;

  /**
   * Score weights for different factors.
   *
   * Anti-patterns have the highest weight as they indicate code quality issues.
   * Cache bubbling is critical for proper cache invalidation.
   * Field optimization affects performance but is less critical.
   * External libraries affect privacy, security, and reliability.
   * Theme suggestions are informational only and not included in scoring.
   */
  protected const SCORE_WEIGHTS = [
    'anti_patterns' => 40,
    'cache_bubbling' => 30,
    'field_optimization' => 15,
    'external_libraries' => 15,
  ];

  /**
   * Common Drupal variables that are not fields.
   */
  protected const COMMON_DRUPAL_VARIABLES = [
    'attributes',
    'title_attributes',
    'content_attributes',
    'label',
    'url',
    'node',
    'user',
    'page',
    'is_front',
    'logged_in',
    'is_admin',
    'directory',
    'theme',
    'base_path',
    'front_page',
    'site_name',
    'site_slogan',
    'title',
    'title_prefix',
    'title_suffix',
    'view_mode',
    'bundle',
    'id',
    'elements',
    'db_is_active',
    'language',
  ];

  /**
   * Anti-patterns to detect with severity levels and tags.
   *
   * Translatable messages and fix instructions live in getAntiPatternTexts().
   *
   * Tags classify the type of issue:
   * - security: Potential security vulnerabilities (XSS, data exposure)
   * - performance: Code that impacts site performance
   * - cache: Cache bubbling or invalidation issues
   * - maintainability: Code that's hard to maintain or violates
   *   separation of concerns
   * - deprecation: Using deprecated functions that will be removed
   * - debug: Debug code that must not be in production
   * - best_practice: Recommended Drupal patterns and standards
   * - privacy: Third-party tracking or data concerns
   * - reliability: External dependencies that may fail.
   */
  protected const ANTI_PATTERNS = [
    // ==========================================================================
    // ERROR: Critical issues that must be fixed
    // ==========================================================================
    'kint' => [
      'pattern' => '/\{\{\s*kint\s*\(/i',
      'severity' => 'error',
      'code' => 'KINT_IN_TWIG',
      'tags' => ['debug', 'security', 'performance'],
    ],
    'dump' => [
      'pattern' => '/\{\{\s*dump\s*\(/i',
      'severity' => 'error',
      'code' => 'DUMP_IN_TWIG',
      'tags' => ['debug', 'security', 'performance'],
    ],
    'drupal_render' => [
      'pattern' => '/drupal_render\s*\(/i',
      'severity' => 'error',
      'code' => 'DRUPAL_RENDER_IN_TWIG',
      'tags' => ['cache', 'performance'],
    ],
    'database_query' => [
      'pattern' => '/\\\\Drupal::database\s*\(\)|db_query\s*\(/i',
      'severity' => 'error',
      'code' => 'DB_QUERY_IN_TWIG',
      'tags' => ['security', 'performance', 'maintainability'],
    ],

    // Render array drilling - CRITICAL: breaks cache and
    // can cause security issues.
    'render_array_drilling_markup' => [
      'pattern' => '/content\.[a-z_]+\s*\[\s*[0-9]+\s*\]\s*\[\s*[\'"]#/',
      'severity' => 'error',
      'code' => 'RENDER_ARRAY_DRILLING',
      'tags' => ['security', 'cache'],
    ],
    'render_array_drilling_items' => [
      'pattern' => '/content\.[a-z_]+\s*\[\s*[\'"]#items[\'"]\s*\]/',
      'severity' => 'error',
      'code' => 'RENDER_ARRAY_DRILLING_ITEMS',
      'tags' => ['cache', 'maintainability'],
    ],
    'render_array_drilling_url' => [
      'pattern' => '/content\.[a-z_]+\s*\[\s*[0-9]+\s*\]\s*\[\s*[\'"]#url[\'"]\s*\]/',
      'severity' => 'error',
      'code' => 'RENDER_ARRAY_DRILLING_URL',
      'tags' => ['cache', 'maintainability'],
    ],

    // |t filter with variables - NEVER do this.
    't_filter_variable' => [
      'pattern' => '/\{\{\s*[a-z_][a-z0-9_]*\s*\|\s*t\s*[}\|]/',
      'severity' => 'error',
      'code' => 'T_FILTER_ON_VARIABLE',
      'exclude' => ['"', "'"],
      'tags' => ['best_practice', 'maintainability'],
    ],

    // ==========================================================================
    // WARNING: Important issues that should be fixed
    // ==========================================================================
    'drupal_entity' => [
      'pattern' => '/drupal_entity\s*\(/i',
      'severity' => 'warning',
      'code' => 'DRUPAL_ENTITY_IN_TWIG',
      'tags' => ['performance', 'cache', 'maintainability'],
    ],
    'node_load' => [
      'pattern' => '/node_load\s*\(/i',
      'severity' => 'warning',
      'code' => 'NODE_LOAD_DEPRECATED',
      'tags' => ['deprecation'],
    ],
    'user_load' => [
      'pattern' => '/user_load\s*\(/i',
      'severity' => 'warning',
      'code' => 'USER_LOAD_DEPRECATED',
      'tags' => ['deprecation'],
    ],
    'entity_load' => [
      'pattern' => '/entity_load\s*\(/i',
      'severity' => 'warning',
      'code' => 'ENTITY_LOAD_DEPRECATED',
      'tags' => ['deprecation'],
    ],
    'render_filter' => [
      'pattern' => '/\|render\b/',
      'severity' => 'warning',
      'code' => 'RENDER_FILTER_INEFFICIENT',
      'tags' => ['performance', 'cache'],
    ],

    // |raw with field values - potential XSS vulnerability.
    'raw_field_value' => [
      'pattern' => '/(?:node|entity|paragraph|media|block|user)\.[a-z_]+\.value\s*\|\s*raw/',
      'severity' => 'warning',
      'code' => 'RAW_FILTER_FIELD_VALUE',
      'tags' => ['security'],
    ],
    'raw_content_field' => [
      'pattern' => '/content\.[a-z_]+\s*\|\s*raw/',
      'severity' => 'warning',
      'code' => 'RAW_FILTER_CONTENT',
      'tags' => ['security'],
    ],
    'safe_join_filter' => [
      'pattern' => '/\|\s*safe_join\b/',
      'severity' => 'warning',
      'code' => 'SAFE_JOIN_FILTER',
      'tags' => ['security'],
    ],

    // Include without isolation - can leak variables
    // and cause unexpected behavior.
    'include_without_isolation' => [
      'pattern' => '/\{\{\s*include\s*\(\s*[\'"][^\'"]+[\'"]\s*,\s*\{[^}]*\}\s*\)\s*\}\}/',
      'severity' => 'warning',
      'code' => 'INCLUDE_WITHOUT_ISOLATION',
      'exclude' => ['with_context', 'only'],
      'tags' => ['maintainability', 'best_practice'],
    ],

    // file_url() with .entity. chain - triggers extra entity load and loses
    // cache metadata. Catches any expression that ends with `.entity.uri`
    // or `.entity.fileuri`, regardless of the root variable, including
    // render array drilling like `item.content['#media']...entity.uri.value`.
    'file_url_entity_chain' => [
      'pattern' => '/file_url\s*\(\s*[^)]*\.entity\.(?:uri|fileuri)\b/i',
      'severity' => 'warning',
      'code' => 'FILE_URL_ENTITY_CHAIN',
      'tags' => ['performance', 'cache', 'maintainability'],
    ],

    // Any other file_url() call in a template (review item).
    // Uses a negative lookahead to avoid double-reporting cases already
    // matched by `file_url_entity_chain`. Even when the argument is a
    // simple variable (e.g. `file_url(icon_path)`), the call still:
    // - invokes the full hook_file_url_alter() chain on every render
    // - bypasses preprocess where the URL could be computed once and
    // cached as part of the render array
    // - costs N times more when placed inside a {% for %} loop
    // It is not always wrong, but it is always worth reviewing.
    'file_url_in_template' => [
      'pattern' => '/file_url\s*\((?![^)]*\.entity\.(?:uri|fileuri)\b)/i',
      'severity' => 'notice',
      'code' => 'FILE_URL_IN_TEMPLATE',
      'tags' => ['performance', 'maintainability', 'best_practice'],
    ],

    // Inline CSS styles in templates.
    'inline_css' => [
      'pattern' => '/<style\b[^>]*>/i',
      'severity' => 'warning',
      'code' => 'INLINE_CSS_IN_TWIG',
      // Exclude email templates (need inline CSS for client compatibility)
      // and Storybook stories.
      'file_exclude' => ['simplenews-', 'mimemail-', '.stories.twig'],
      'tags' => ['maintainability', 'best_practice'],
    ],

    // Inline JavaScript in templates.
    'inline_js' => [
      'pattern' => '/<script\b[^>]*>/i',
      'severity' => 'warning',
      'code' => 'INLINE_JS_IN_TWIG',
      'exclude' => ['application/ld+json', 'application/json'],
      // Exclude email templates (need inline JS for client compatibility)
      // and Storybook stories.
      'file_exclude' => ['simplenews-', 'mimemail-', '.stories.twig'],
      'tags' => ['maintainability', 'best_practice'],
    ],
    'inline_style_attribute' => [
      'pattern' => '/\sstyle\s*=\s*["\']/i',
      'severity' => 'warning',
      'code' => 'INLINE_STYLE_ATTRIBUTE',
      'file_exclude' => ['simplenews-', 'mimemail-', '.stories.twig'],
      'tags' => ['maintainability', 'best_practice'],
    ],

    // ==========================================================================
    // NOTICE: Best practice suggestions
    // ==========================================================================
    'static_service' => [
      'pattern' => '/\\\\Drupal::service\s*\(/i',
      'severity' => 'info',
      'code' => 'STATIC_SERVICE_CALL',
      'tags' => ['best_practice', 'maintainability'],
    ],
    'drupal_static' => [
      'pattern' => '/\\\\Drupal::[a-zA-Z]+\s*\(/i',
      'severity' => 'info',
      'code' => 'DRUPAL_STATIC_CALL',
      'exclude' => ['\\Drupal::service', '\\Drupal::database'],
      'tags' => ['best_practice', 'maintainability'],
    ],

    // Attributes as strings instead of using Attributes object - SECURITY RISK.
    'attributes_as_string' => [
      'pattern' => '/<[a-z]+\s+class\s*=\s*["\'][^"\']*\{\{[^}]+\}\}/',
      'severity' => 'error',
      'code' => 'ATTRIBUTES_AS_STRING',
      'tags' => ['security', 'cache', 'best_practice'],
    ],

    // ==========================================================================
    // NOTICE: Documentation quality (detected programmatically, not by regex)
    // ==========================================================================
    'missing_documentation' => [
      'pattern' => NULL,
      'severity' => 'notice',
      'code' => 'MISSING_TEMPLATE_DOCUMENTATION',
      'tags' => ['maintainability', 'best_practice'],
    ],
    'incomplete_documentation' => [
      'pattern' => NULL,
      'severity' => 'notice',
      'code' => 'INCOMPLETE_TEMPLATE_DOCUMENTATION',
      'tags' => ['maintainability', 'best_practice'],
    ],
  ];

  /**
   * Gets the translatable texts of the anti-patterns.
   *
   * The 'fix' entry holds the explanation parts accepted by
   * \Drupal\audit\Service\AuditComponentBuilder::explanation().
   *
   * @return array<string, array{message: string, fix: array<int|string, mixed>}>
   *   Message and fix explanation parts, keyed like self::ANTI_PATTERNS.
   */
  protected function getAntiPatternTexts(): array {
    return [
      'kint' => [
        'message' => (string) $this->t('Debug function kint() found in template'),
        'fix' => [
          'problem' => $this->t('The <code>kint()</code> function outputs debug information and must never be in production code. It exposes internal data structures and can reveal sensitive information. Additionally, kint is extremely slow and will severely impact page load times.'),
          'solution' => $this->t("Remove the <code>{{ kint(...) }}</code> call entirely. If you need to debug, use it only locally and ensure it's removed before committing."),
        ],
      ],
      'dump' => [
        'message' => (string) $this->t('Debug function dump() found in template'),
        'fix' => [
          'problem' => $this->t('The <code>dump()</code> function outputs debug information and must never be in production code. It can expose sensitive data and slow down page rendering.'),
          'solution' => $this->t('Remove the <code>{{ dump(...) }}</code> call entirely. For debugging, use it only locally with Twig debug mode enabled.'),
        ],
      ],
      'drupal_render' => [
        'message' => (string) $this->t('Using drupal_render() breaks render system and cache bubbling'),
        'fix' => [
          'problem' => $this->t("Calling <code>drupal_render()</code> in a template bypasses Drupal's lazy rendering system. This breaks cache metadata bubbling and can cause stale content or cache issues."),
          'solution' => $this->t('Let Drupal handle rendering automatically. Instead of <code>{{ drupal_render(content.field_name) }}</code>, simply use <code>{{ content.field_name }}</code>. Drupal will render it at the appropriate time with proper cache handling.'),
        ],
      ],
      'database_query' => [
        'message' => (string) $this->t('Direct database query in template'),
        'fix' => [
          'problem' => $this->t('Database queries in templates violate the separation of concerns principle. Templates should only handle presentation, not data retrieval. This also makes caching difficult and can cause performance issues.'),
          'solution' => $this->t('Move the database query to a preprocess function or a service. Pass the results to the template as a variable.'),
          [
            'label' => $this->t('Example in your .theme file:'),
            'code' => "function mytheme_preprocess_node(&\$variables) {\n  \$variables['my_data'] = \\Drupal::database()->query(...)->fetchAll();\n}",
          ],
        ],
      ],
      'render_array_drilling_markup' => [
        'message' => (string) $this->t("Render array drilling detected (accessing [0]['#markup'] or similar)"),
        'fix' => [
          'problem' => $this->t("Accessing render array internals like <code>content.field_name[0]['#markup']</code> bypasses field formatters, breaks cache metadata bubbling, and can expose unescaped content leading to XSS vulnerabilities."),
          'solution' => $this->t("Render the field directly: <code>{{ content.field_name }}</code>. If you need just the value, use a preprocess function to extract it safely, or use the Twig Tweak module's <code>|field_value</code> filter."),
        ],
      ],
      'render_array_drilling_items' => [
        'message' => (string) $this->t("Render array drilling detected (accessing ['#items'])"),
        'fix' => [
          'problem' => $this->t("Accessing <code>['#items']</code> from a render array breaks the render pipeline and loses cache metadata. The #items property is internal to the render system."),
          'solution' => $this->t('Use a field formatter to display items as needed, or extract values in a preprocess function. For iteration, access the entity directly: <code>{% for item in node.field_name %}</code>.'),
        ],
      ],
      'render_array_drilling_url' => [
        'message' => (string) $this->t("Render array drilling detected (accessing ['#url'])"),
        'fix' => [
          'problem' => $this->t("Extracting URLs from render arrays like <code>content.field_link[0]['#url']</code> bypasses the render system and loses cache metadata."),
          'solution' => $this->t('Extract the URL in a preprocess function:'),
          ['code' => "\$variables['my_url'] = \$node->field_link->first()->getUrl()->toString();"],
          ['text' => $this->t('Then use <code>{{ my_url }}</code> in the template.')],
        ],
      ],
      't_filter_variable' => [
        'message' => (string) $this->t('|t filter used directly on a variable'),
        'fix' => [
          'problem' => $this->t('Using <code>{{ variable|t }}</code> is incorrect. The <code>|t</code> filter is only for literal strings that can be extracted by translation tools. Variables cannot be translated this way.'),
          'solution' => $this->t('For literal strings, use: <code>{{ "Hello world"|t }}</code>. For dynamic content, either:'),
          [
            'label' => $this->t('Translate in preprocess:'),
            'code' => "\$variables['message'] = t('Hello @name', ['@name' => \$name]);",
          ],
          [
            'label' => $this->t('Use <code>{% trans %}</code>:'),
            'code' => '{% trans %}Hello {{ name }}{% endtrans %}',
          ],
        ],
      ],
      'drupal_entity' => [
        'message' => (string) $this->t('Entity loaded directly in template using drupal_entity()'),
        'fix' => [
          'problem' => $this->t('Loading entities in templates using <code>drupal_entity()</code> mixes data retrieval with presentation. This bypasses proper cache metadata bubbling (cache tags, contexts, max-age) and makes templates harder to maintain. Entity loads in templates are not cached and can cause performance issues.'),
          'solution' => $this->t('Load and render the entity in a preprocess function using the entity view builder, then pass it to the template:'),
          ['code' => "\$variables['related_node'] = \\Drupal::entityTypeManager()->getViewBuilder('node')->view(\$node, 'teaser');"],
          ['text' => $this->t('This ensures proper cache metadata bubbling.')],
        ],
      ],
      'node_load' => [
        'message' => (string) $this->t('Uses deprecated node_load() function'),
        'fix' => [
          'problem' => $this->t('The <code>node_load()</code> function is deprecated since Drupal 8.0.0 and will be removed in a future version.'),
          'solution' => $this->t('Use the entity type manager instead:'),
          ['code' => "\\Drupal::entityTypeManager()->getStorage('node')->load(\$nid)"],
          ['text' => $this->t('Or simply: <code>Node::load($nid)</code> (with proper use statement).')],
        ],
      ],
      'user_load' => [
        'message' => (string) $this->t('Uses deprecated user_load() function'),
        'fix' => [
          'problem' => $this->t('The <code>user_load()</code> function is deprecated since Drupal 8.0.0 and will be removed in a future version.'),
          'solution' => $this->t('Use the entity type manager instead:'),
          ['code' => "\\Drupal::entityTypeManager()->getStorage('user')->load(\$uid)"],
          ['text' => $this->t('Or simply: <code>User::load($uid)</code> (with proper use statement).')],
        ],
      ],
      'entity_load' => [
        'message' => (string) $this->t('Uses deprecated entity_load() function'),
        'fix' => [
          'problem' => $this->t('The <code>entity_load()</code> function is deprecated since Drupal 8.0.0 and will be removed in a future version.'),
          'solution' => $this->t('Use the entity type manager:'),
          ['code' => "\\Drupal::entityTypeManager()->getStorage(\$entity_type)->load(\$id)"],
        ],
      ],
      'render_filter' => [
        'message' => (string) $this->t('Using |render filter - may cause performance issues on high traffic sites'),
        'fix' => [
          'problem' => $this->t('The <code>|render</code> filter forces immediate rendering, which can hurt performance on high traffic sites by preventing render caching optimizations.'),
          'solution' => $this->t("If you need just the value, access it directly via the entity: <code>{{ node.field_name.value }}</code>. If you need to render for cache metadata but access values, use: <code>{% set _cache = content.field_name %}{{ node.field_name.value }}</code>. Alternatively, use Twig Tweak's <code>|field_raw</code> filter."),
        ],
      ],
      'raw_field_value' => [
        'message' => (string) $this->t('|raw filter used with entity field value - potential XSS vulnerability'),
        'fix' => [
          'problem' => $this->t("Using <code>|raw</code> on a field value like <code>{{ node.body.value|raw }}</code> bypasses Twig's auto-escaping. If the field contains user-supplied content, this can lead to XSS (Cross-Site Scripting) attacks."),
          'solution' => $this->t('Use the formatted field output which is already sanitized: <code>{{ content.body }}</code>. If you must use raw values, sanitize in a preprocess function using <code>\Drupal\Component\Utility\Xss::filter()</code> or <code>check_markup()</code>.'),
        ],
      ],
      'raw_content_field' => [
        'message' => (string) $this->t('|raw filter used on content field - usually unnecessary'),
        'fix' => [
          'problem' => $this->t("Using <code>|raw</code> on content arrays like <code>{{ content.field_name|raw }}</code> is usually unnecessary because Drupal's render arrays handle escaping automatically. Adding |raw can introduce security vulnerabilities."),
          'solution' => $this->t('Simply render without the raw filter: <code>{{ content.field_name }}</code>. Drupal will handle the escaping appropriately based on the field formatter.'),
        ],
      ],
      'safe_join_filter' => [
        'message' => (string) $this->t('|safe_join marks output as safe, bypassing auto-escaping'),
        'fix' => [
          'problem' => $this->t('The <code>|safe_join</code> filter marks the joined output as safe, bypassing Twig auto-escaping. If any joined value contains user-supplied content, this can lead to XSS.'),
          'solution' => $this->t("Ensure every joined value is pre-sanitized, or build the list from already-escaped render arrays. Prefer <code>{{ items|join(', ') }}</code> when the values are plain text that should be escaped."),
        ],
      ],
      'include_without_isolation' => [
        'message' => (string) $this->t('Include without isolation - may cause variable leakage'),
        'fix' => [
          'problem' => $this->t('Including templates without isolation passes all parent variables to the included template. This can cause unexpected behavior and makes templates harder to reuse.'),
          'solution' => $this->t('Add <code>with_context = false</code> or use <code>only</code>:'),
          ['code' => "{{ include('template.html.twig', {var: value}, with_context = false) }}"],
          [
            'label' => $this->t('Or:'),
            'code' => "{% include 'template.html.twig' with {var: value} only %}",
          ],
        ],
      ],
      'file_url_entity_chain' => [
        'message' => (string) $this->t('file_url() with .entity. chain triggers an unnecessary entity load and loses cache metadata'),
        'fix' => [
          'problem' => $this->t("Calling <code>file_url()</code> with a chained <code>.entity.uri</code> expression — for example <code>{{ file_url(node.field_image.entity.uri.value) }}</code> or <code>{{ file_url(item.content['#media'].field_media_document.entity.uri.value) }}</code> — has two costs:"),
          [
            'details' => [
              [
                'label' => $this->t('Unnecessary entity load:'),
                'value' => $this->t('The <code>.entity</code> step forces Drupal to load the referenced entity (file, media, image) just to read its URI. If the file is already available as a render array or entity in the template, this load is redundant and may trigger database queries.'),
              ],
              [
                'label' => $this->t('Lost cache metadata:'),
                'value' => $this->t("Bypassing the render system means the file's cache tags do not bubble up, so the page can show stale URLs after the file is replaced."),
              ],
            ],
          ],
          [
            'label' => $this->t('Solution (preferred):'),
            'text' => $this->t('Prepare the URL in a preprocess function and pass it as a simple variable:'),
          ],
          ['code' => "\$variables['document_url'] = \$node->field_pdf->entity?->createFileUrl();"],
          ['text' => $this->t('Then in the template: <code>{{ document_url }}</code>.')],
          [
            'label' => $this->t('Solution (if the call must stay in the template):'),
            'text' => $this->t('Force cache bubbling first by rendering the content field, then access the URI:'),
          ],
          ['code' => "{% set _cache = content.field_image %}\n{{ file_url(node.field_image.entity.uri.value) }}"],
        ],
      ],
      'file_url_in_template' => [
        'message' => (string) $this->t('file_url() called in template - consider preparing the URL in preprocess'),
        'fix' => [
          [
            'label' => $this->t('Why this is a smell:'),
            'text' => $this->t('Calling <code>file_url()</code> inside a Twig template is rarely necessary and shifts logic that belongs in preprocess into the presentation layer.'),
          ],
          ['text' => $this->t("On every render, Drupal's <code>file_url()</code> internally calls <code>FileUrlGenerator::generateString()</code>, which:")],
          [
            'items' => [
              $this->t('Invokes the full <code>hook_file_url_alter()</code> chain on every call. Modules that hook in (CDN, image styles, S3, media access) may run additional logic and even hit the database.'),
              $this->t('Resolves the stream wrapper via the <code>stream_wrapper_manager</code> service and calls <code>$wrapper->getExternalUrl()</code>.'),
              $this->t('Calls <code>transformRelative()</code>, which inspects the current <code>Request</code> to rewrite the host.'),
            ],
          ],
          ['text' => $this->t('Per call this is fast in isolation, but inside a <code>{% for %}</code> loop it multiplies by every iteration, and the alter hooks make the real cost site-dependent and unpredictable.')],
          [
            'label' => $this->t('Solution (preferred):'),
            'text' => $this->t('Compute the URL once in a preprocess function and pass it as a variable:'),
          ],
          ['code' => "// In MYTHEME.theme\nfunction mytheme_preprocess_node(array &\$variables): void {\n  \$variables['icon_url'] = \\Drupal::service('file_url_generator')\n    ->generateString('public://icons/home.svg');\n}"],
          ['text' => $this->t('Then in the template, simply: <code>&lt;img src="{{ icon_url }}"&gt;</code>.')],
          ['text' => $this->t('For files attached to entities, prefer <code>$file->createFileUrl()</code> in preprocess, which returns a relative URL string without an extra service call.')],
          [
            'label' => $this->t('Legitimate cases:'),
            'text' => $this->t('The call is acceptable when the URI genuinely cannot be resolved earlier (e.g. inside a deeply reused component template that receives a raw URI from the parent). In those cases, this notice can be dismissed.'),
          ],
        ],
      ],
      'inline_css' => [
        'message' => (string) $this->t('Inline CSS styles found in template'),
        'fix' => [
          'problem' => $this->t('Embedding CSS styles directly in Twig templates using <code>&lt;style&gt;</code> tags is a bad practice that harms maintainability:'),
          [
            'items' => [
              $this->t("Styles cannot be aggregated or minified by Drupal's asset system"),
              $this->t('CSS becomes scattered across multiple template files'),
              $this->t('Harder to maintain consistent styling across the site'),
              $this->t('Cannot leverage browser caching for CSS'),
            ],
          ],
          'solution' => $this->t('Move CSS to a dedicated stylesheet file and attach it via a library:'),
          [
            'items' => [
              $this->t('Create a CSS file in your theme: <code>css/components/my-component.css</code>'),
              $this->t('Define a library in <code>THEME.libraries.yml</code>'),
              $this->t("Attach the library in the template: <code>{{ attach_library('THEME/my-component') }}</code>"),
            ],
          ],
        ],
      ],
      'inline_js' => [
        'message' => (string) $this->t('Inline JavaScript found in template'),
        'fix' => [
          'problem' => $this->t('Embedding JavaScript directly in Twig templates using <code>&lt;script&gt;</code> tags is a bad practice that harms maintainability:'),
          [
            'items' => [
              $this->t("Scripts cannot be aggregated or minified by Drupal's asset system"),
              $this->t('JavaScript becomes scattered across multiple template files'),
              $this->t('Cannot leverage browser caching for JS'),
              $this->t('Harder to debug and maintain'),
              $this->t('May cause issues with Content Security Policy (CSP)'),
            ],
          ],
          'solution' => $this->t('Move JavaScript to a dedicated file and attach it via a library:'),
          [
            'items' => [
              $this->t('Create a JS file in your theme: <code>js/components/my-component.js</code>'),
              $this->t('Define a library in <code>THEME.libraries.yml</code>'),
              $this->t("Attach the library in the template: <code>{{ attach_library('THEME/my-component') }}</code>"),
              $this->t('Use <code>drupalSettings</code> to pass dynamic data from PHP to JavaScript'),
            ],
          ],
        ],
      ],
      'inline_style_attribute' => [
        'message' => (string) $this->t('Inline style attribute bypasses CSS aggregation'),
        'fix' => [
          'problem' => $this->t('Inline <code>style="..."</code> attributes bypass Drupal\'s CSS aggregation, make theming harder to maintain, and cannot be cached separately.'),
          'solution' => $this->t('Move the styles to a CSS file and attach it via a <code>*.libraries.yml</code> library, applying classes to the markup instead of inline styles.'),
        ],
      ],
      'static_service' => [
        'message' => (string) $this->t('Static service call detected in template'),
        'fix' => [
          'recommendation' => $this->t("While <code>\Drupal::service()</code> works in templates, it's better practice to inject services in preprocess functions. This improves testability and follows Drupal's dependency injection patterns."),
          'better_approach' => $this->t('Call the service in your preprocess function and pass the result to the template as a variable.'),
        ],
      ],
      'drupal_static' => [
        'message' => (string) $this->t('Static Drupal call detected in template'),
        'fix' => [
          'recommendation' => $this->t('Static calls like <code>\Drupal::currentUser()</code> work but mix logic with presentation. Templates should focus on displaying data, not retrieving it.'),
          'better_approach' => $this->t('Move the call to a preprocess function:'),
          ['code' => "\$variables['current_user'] = \\Drupal::currentUser();"],
          ['text' => $this->t('Then use <code>{{ current_user.displayName }}</code> in the template.')],
        ],
      ],
      'attributes_as_string' => [
        'message' => (string) $this->t('Dynamic class in HTML attribute string - potential XSS vulnerability'),
        'fix' => [
          [
            'label' => $this->t('Security Issue:'),
            'text' => $this->t('Building attributes as strings like <code>&lt;div class="base {{ class }}"&gt;</code> is a <strong>security vulnerability</strong>. If the variable contains user input, it can lead to Cross-Site Scripting (XSS) attacks because Twig\'s auto-escaping does not protect against attribute injection.'),
          ],
          [
            'label' => $this->t('Example of attack:'),
            'text' => $this->t('If <code>class</code> contains <code>foo" onclick="alert(1)</code>, the resulting HTML would be:'),
          ],
          ['code' => '<div class="base foo" onclick="alert(1)">'],
          [
            'label' => $this->t('Correct approach:'),
            'text' => $this->t("Always use Drupal's Attributes object which properly escapes all values:"),
          ],
          ['code' => "{% set classes = ['base', my_class|clean_class] %}\n<div{{ attributes.addClass(classes) }}>"],
          ['text' => $this->t('The <code>|clean_class</code> filter sanitizes the value, and the Attributes object ensures proper HTML escaping. This also allows contributed modules to add their own attributes safely.')],
        ],
      ],
      'missing_documentation' => [
        'message' => (string) $this->t('Template file is missing documentation comment'),
        'fix' => [
          'recommendation' => $this->t("Every Twig template should start with a documentation comment that describes the template's purpose and available variables. This improves maintainability and helps other developers understand the template."),
          [
            'label' => $this->t('Add a documentation block like this:'),
            'code' => "{#\n/**\n * @file\n * Template for displaying [description].\n *\n * Available variables:\n * - content: The render array with all fields.\n * - attributes: HTML attributes for the container.\n */\n#}",
          ],
        ],
      ],
      'incomplete_documentation' => [
        'message' => (string) $this->t('Template has a comment but lacks proper documentation'),
        'fix' => [
          'recommendation' => $this->t("The template has a comment at the start, but it doesn't contain proper documentation. Good documentation should include the <code>@file</code> tag and describe available variables."),
          [
            'label' => $this->t('Improve the documentation to include:'),
            'items' => [
              $this->t('<code>@file</code> - Identifies this as a file-level documentation'),
              $this->t('A brief description of what the template displays'),
              $this->t('<code>Available variables:</code> section listing the variables passed to the template'),
            ],
          ],
        ],
      ],
    ];
  }

  /**
   * Gets the anti-patterns with their translated message and fix texts.
   *
   * @return array<string, array<string, mixed>>
   *   Anti-patterns keyed like self::ANTI_PATTERNS.
   */
  protected function getAntiPatterns(): array {
    $texts = $this->getAntiPatternTexts();
    $patterns = [];
    foreach (self::ANTI_PATTERNS as $key => $pattern) {
      $patterns[$key] = $pattern + $texts[$key];
    }
    return $patterns;
  }

  /**
   * Cached scan directories.
   *
   * @var list<string>|null
   */
  protected ?array $scanDirectories = NULL;

  /**
   * Cached compiled regex patterns for anti-patterns.
   *
   * @var array<string, array<string, mixed>>|null
   */
  protected ?array $compiledPatterns = NULL;

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->configFactory = $container->get('config.factory');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function buildConfigurationForm(array $config): array {
    return [
      'ignore_cache_analysis' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore cache bubbling analysis'),
        '#description' => $this->t('Skip detection of {{ content }} usage and cache metadata bubbling issues.'),
        '#default_value' => $config['ignore_cache_analysis'] ?? FALSE,
      ],
      'ignore_anti_patterns' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore anti-patterns analysis'),
        '#description' => $this->t('Skip detection of performance anti-patterns like drupal_entity(), database queries, etc.'),
        '#default_value' => $config['ignore_anti_patterns'] ?? FALSE,
      ],
      'ignore_field_sync' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore field synchronization analysis'),
        '#description' => $this->t('Skip detection of fields configured in view modes but not used in templates, and vice versa.'),
        '#default_value' => $config['ignore_field_sync'] ?? FALSE,
      ],
      'ignore_theme_suggestions' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore theme suggestions analysis'),
        '#description' => $this->t('Skip listing of theme hook suggestions registered from custom modules and themes.'),
        '#default_value' => $config['ignore_theme_suggestions'] ?? FALSE,
      ],
      'ignore_preprocess_analysis' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore preprocess anti-patterns analysis'),
        '#description' => $this->t('Skip detection of drupal_render() and other anti-patterns in preprocess hooks.'),
        '#default_value' => $config['ignore_preprocess_analysis'] ?? FALSE,
      ],
      'ignore_external_libraries' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Ignore external libraries analysis'),
        '#description' => $this->t('Skip detection of external CSS/JS libraries in *.libraries.yml files (CDN, unpkg, etc.).'),
        '#default_value' => $config['ignore_external_libraries'] ?? FALSE,
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function getAuditChecks(): array {
    return [
      'cache_bubbling' => [
        'label' => $this->t('Cache Bubbling'),
        'description' => $this->t('Detects entity templates that access fields individually without rendering {{ content }}, which causes cache metadata to not bubble correctly and can lead to stale content.'),
        'file_types' => ['twig'],
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['cache_bubbling'],
        'file_key' => 'cache_bubbling',
        'score_factor_key' => 'cache_bubbling',
      ],
      'anti_patterns' => [
        'label' => $this->t('Twig Anti-Patterns'),
        'description' => $this->t('Detects problematic patterns in Twig templates: debug functions (kint, dump), drupal_render(), database queries, render array drilling, unsafe |raw filter usage, |t filter on variables, and deprecated entity load functions.'),
        'file_types' => ['twig'],
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['anti_patterns'],
        'file_key' => 'anti_patterns',
        'score_factor_key' => 'anti_patterns',
        'extra_file_keys' => ['preprocess_antipatterns'],
      ],
      'field_sync' => [
        'label' => $this->t('Field Rendering Optimization'),
        'description' => $this->t('Compares fields used in Twig templates against fields configured in entity view modes. Detects fields configured but not rendered, and fields rendered but not configured.'),
        'file_types' => ['twig', 'config'],
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['field_optimization'],
        'file_key' => 'field_sync',
        'score_factor_key' => 'field_optimization',
      ],
      'theme_suggestions' => [
        'label' => $this->t('Theme Suggestions'),
        'description' => $this->t('Lists custom theme suggestion hooks registered in modules and themes. Informational only, does not affect the audit score.'),
        'file_types' => ['php'],
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'theme_suggestions',
        'score_factor_key' => NULL,
      ],
      'preprocess_antipatterns' => [
        'label' => $this->t('Preprocess Anti-Patterns'),
        'description' => $this->t('Detects anti-patterns in preprocess hooks: drupal_render(), renderer service render(), and debug functions (kint, dump) that should not be in production code.'),
        'file_types' => ['php'],
        // Note: This is combined with anti_patterns for scoring purposes.
        'affects_score' => FALSE,
        'weight' => 0,
        'file_key' => 'preprocess_antipatterns',
        'score_factor_key' => NULL,
      ],
      'external_libraries' => [
        'label' => $this->t('External Libraries'),
        'description' => $this->t('Detects CSS and JS files loaded from external CDNs or URLs in *.libraries.yml files. External resources can cause privacy, performance, reliability, and security concerns.'),
        'file_types' => ['yml'],
        'affects_score' => TRUE,
        'weight' => self::SCORE_WEIGHTS['external_libraries'],
        'file_key' => 'external_libraries',
        'score_factor_key' => 'external_libraries',
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function analyze(): array {
    $twig_config = $this->configFactory->get('audit_twig.settings');

    // Only track stats needed for score calculations.
    $stats = [
      'templates_without_content' => 0,
      'anti_pattern_count' => 0,
      'missing_fields_count' => 0,
      'unknown_fields_count' => 0,
    ];

    // Analyze all templates first to gather data.
    $template_analysis = $this->analyzeAllTemplates();

    // Run all analysis sections based on configuration.
    $files = $this->runAnalysisSections($twig_config, $template_analysis, $stats);

    $scores = $this->calculateScores($stats, $files);

    if (empty($files)) {
      $output = $this->createResult([], 0, 0, 0);
      $output['score'] = $scores;
      return $output;
    }

    return [
      '_files' => $files,
      'score' => $scores,
    ];
  }

  /**
   * Runs all analysis sections based on configuration.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $twig_config
   *   The Twig audit configuration.
   * @param array<string, array<string, mixed>> $template_analysis
   *   The template analysis data.
   * @param array<string, int> $stats
   *   The stats array to update (passed by reference).
   *
   * @return array<string, array<string, mixed>>
   *   The files array with analysis results.
   */
  protected function runAnalysisSections(
    $twig_config,
    array $template_analysis,
    array &$stats,
  ): array {
    $files = [];

    $this->runCacheBubblingSection($twig_config, $template_analysis, $files, $stats);
    $this->runAntiPatternsSection($twig_config, $template_analysis, $files, $stats);
    $this->runFieldSyncSection($twig_config, $template_analysis, $files, $stats);
    $this->runThemeSuggestionsSection($twig_config, $files);
    $this->runPreprocessSection($twig_config, $files, $stats);
    $this->runExternalLibrariesSection($twig_config, $files, $stats);

    return $files;
  }

  /**
   * Runs cache bubbling analysis if enabled.
   *
   * @param mixed $twig_config
   *   The Twig audit configuration.
   * @param array<string, array<string, mixed>> $template_analysis
   *   The template analysis data.
   * @param array<string, array<string, mixed>> $files
   *   The files array (by reference).
   * @param array<string, int> $stats
   *   The stats array (by reference).
   */
  protected function runCacheBubblingSection(
    $twig_config,
    array $template_analysis,
    array &$files,
    array &$stats,
  ): void {
    if ($twig_config->get('ignore_cache_analysis')) {
      return;
    }
    $cache_results = $this->analyzeCacheBubbling($template_analysis);
    $files['cache_bubbling'] = $cache_results;
    $stats['templates_without_content'] = (int) ($cache_results['stats']['without_content'] ?? 0);
  }

  /**
   * Runs anti-patterns analysis if enabled.
   *
   * @param mixed $twig_config
   *   The Twig audit configuration.
   * @param array<string, array<string, mixed>> $template_analysis
   *   The template analysis data.
   * @param array<string, array<string, mixed>> $files
   *   The files array (by reference).
   * @param array<string, int> $stats
   *   The stats array (by reference).
   */
  protected function runAntiPatternsSection(
    $twig_config,
    array $template_analysis,
    array &$files,
    array &$stats,
  ): void {
    if ($twig_config->get('ignore_anti_patterns')) {
      return;
    }
    $results = $this->analyzeAntiPatterns($template_analysis);
    $files['anti_patterns'] = $results;
    $stats['anti_pattern_count'] = count($results['results'] ?? []);
  }

  /**
   * Runs field sync analysis if enabled.
   *
   * @param mixed $twig_config
   *   The Twig audit configuration.
   * @param array<string, array<string, mixed>> $template_analysis
   *   The template analysis data.
   * @param array<string, array<string, mixed>> $files
   *   The files array (by reference).
   * @param array<string, int> $stats
   *   The stats array (by reference).
   */
  protected function runFieldSyncSection(
    $twig_config,
    array $template_analysis,
    array &$files,
    array &$stats,
  ): void {
    if ($twig_config->get('ignore_field_sync')) {
      return;
    }
    $results = $this->analyzeFieldSync($template_analysis);
    $files['field_sync'] = $results;
    $stats['missing_fields_count'] = (int) ($results['stats']['missing'] ?? 0);
    $stats['unknown_fields_count'] = (int) ($results['stats']['unknown'] ?? 0);
  }

  /**
   * Runs theme suggestions analysis if enabled.
   *
   * @param mixed $twig_config
   *   The Twig audit configuration.
   * @param array<string, array<string, mixed>> $files
   *   The files array (by reference).
   */
  protected function runThemeSuggestionsSection(
    $twig_config,
    array &$files,
  ): void {
    if ($twig_config->get('ignore_theme_suggestions')) {
      return;
    }
    $files['theme_suggestions'] = $this->analyzeThemeSuggestions();
  }

  /**
   * Runs preprocess anti-patterns analysis if enabled.
   *
   * @param mixed $twig_config
   *   The Twig audit configuration.
   * @param array<string, array<string, mixed>> $files
   *   The files array (by reference).
   * @param array<string, int> $stats
   *   The stats array (by reference).
   */
  protected function runPreprocessSection(
    $twig_config,
    array &$files,
    array &$stats,
  ): void {
    if ($twig_config->get('ignore_preprocess_analysis')) {
      return;
    }
    $results = $this->analyzePreprocessAntiPatterns();
    $files['preprocess_antipatterns'] = $results;
    $stats['anti_pattern_count'] += count($results['results'] ?? []);
  }

  /**
   * Runs external libraries analysis if enabled.
   *
   * @param mixed $twig_config
   *   The Twig audit configuration.
   * @param array<string, array<string, mixed>> $files
   *   The files array (by reference).
   * @param array<string, int> $stats
   *   The stats array (by reference).
   */
  protected function runExternalLibrariesSection(
    $twig_config,
    array &$files,
    array &$stats,
  ): void {
    if ($twig_config->get('ignore_external_libraries')) {
      return;
    }
    $results = $this->analyzeExternalLibraries();
    $files['external_libraries'] = $results;
    $stats['external_libraries_count'] = count($results['results'] ?? []);
  }

  /**
   * Analyzes all Twig templates and extracts metadata.
   *
   * @return array<string, array<string, mixed>>
   *   Array of template analysis data.
   */
  protected function analyzeAllTemplates(): array {
    $templates = [];
    $paths_to_scan = $this->getScanDirectories();
    $excludes = $this->getExcludePatterns();

    foreach ($paths_to_scan as $path) {
      $twig_files = $this->findTwigFiles($path);

      // @phpstan-ignore identical.alwaysFalse
      if ($twig_files === FALSE) {
        continue;
      }

      foreach ($twig_files as $file) {
        if ($this->isExcludedPath($file, basename($file), $excludes)) {
          continue;
        }

        $content = file_get_contents($file);
        if ($content === FALSE) {
          continue;
        }

        $file_relative = str_replace(DRUPAL_ROOT . '/', '', $file);
        $filename = basename($file, '.html.twig');

        $template_info = [
          'file' => $file_relative,
          'filename' => $filename,
          'content' => $content,
          'entity_type' => NULL,
          'bundle' => NULL,
          'view_mode' => NULL,
          'uses_full_content' => FALSE,
          'uses_content_without' => FALSE,
          'uses_individual_fields' => FALSE,
          'fields_used' => [],
          'fields_in_without' => [],
          'anti_patterns' => [],
        ];

        // Parse template name for entity/bundle/viewmode.
        $this->parseTemplateName($filename, $template_info);

        // Analyze content usage.
        $this->analyzeContentUsage($content, $template_info);

        // Extract fields used.
        $this->extractFieldsUsed($content, $template_info);

        // Detect anti-patterns.
        $this->detectAntiPatterns($content, $template_info);

        $templates[$file_relative] = $template_info;
      }
    }

    return $templates;
  }

  /**
   * Parses template filename to extract entity type, bundle, and view mode.
   *
   * @param string $filename
   *   The template filename without extension.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function parseTemplateName(string $filename, array &$info): void {
    // Drupal template naming: entity-type--bundle--viewmode.html.twig
    // Examples: node--article--teaser, taxonomy-term--tags--full.
    // Template file names turn the "_" of the suggestion into "-", and
    // machine names never contain "-", so the bundle and view mode machine
    // names are restored by turning "-" back into "_".
    $parts = array_map(static fn(string $part): string => strtr($part, '-', '_'), explode('--', $filename));

    if ($parts[0] === '') {
      return;
    }

    $entity_type = $this->normalizeEntityType($parts[0]);
    if (!$this->isValidEntityType($entity_type)) {
      return;
    }

    $info['entity_type'] = $entity_type;

    if (count($parts) === 2) {
      // Could be bundle or view mode.
      if ($this->isViewMode($parts[1])) {
        $info['view_mode'] = $parts[1];
      }
      else {
        $info['bundle'] = $parts[1];
        $info['view_mode'] = 'default';
      }
    }
    elseif (count($parts) >= 3) {
      $info['bundle'] = $parts[1];
      $info['view_mode'] = $parts[2];
    }
  }

  /**
   * Normalizes entity type from template name.
   *
   * @param string $name
   *   The entity type name from template.
   *
   * @return string
   *   Normalized entity type.
   */
  protected function normalizeEntityType(string $name): string {
    $mappings = [
      'node' => 'node',
      'taxonomy-term' => 'taxonomy_term',
      'block' => 'block_content',
      'block-content' => 'block_content',
      'paragraph' => 'paragraph',
      'media' => 'media',
      'user' => 'user',
      'comment' => 'comment',
      'field' => 'field',
    ];

    return $mappings[$name] ?? str_replace('-', '_', $name);
  }

  /**
   * Checks if entity type is valid.
   *
   * @param string $entity_type
   *   The entity type to check.
   *
   * @return bool
   *   TRUE if valid.
   */
  protected function isValidEntityType(string $entity_type): bool {
    $valid_types = [
      'node',
      'taxonomy_term',
      'block_content',
      'paragraph',
      'media',
      'user',
      'comment',
    ];
    return in_array($entity_type, $valid_types, TRUE);
  }

  /**
   * Checks if a string is likely a view mode.
   *
   * @param string $name
   *   The name to check.
   *
   * @return bool
   *   TRUE if likely a view mode.
   */
  protected function isViewMode(string $name): bool {
    $common_view_modes = [
      'default',
      'full',
      'teaser',
      'search_result',
      'search_index',
      'rss',
      'token',
      'preview',
      'compact',
      'card',
      'featured',
      'mini',
      'embedded',
    ];
    return in_array($name, $common_view_modes, TRUE);
  }

  /**
   * Analyzes content variable usage in template.
   *
   * @param string $content
   *   The template content.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function analyzeContentUsage(string $content, array &$info): void {
    // Initialize comment detection flags.
    $info['content_is_commented'] = FALSE;
    $info['content_commented_line'] = NULL;
    $info['content_in_documentation'] = FALSE;

    // Detect if {{ content }} is inside a Twig comment.
    $this->detectCommentedContent($content, $info);

    // Strip Twig comments before analyzing content usage.
    // This ensures we only detect actual rendered code, not commented code.
    $content_without_comments = preg_replace('/\{#.*?#\}/s', '', $content) ?? $content;

    // Detect actual content variable usage patterns.
    $this->detectContentVariableUsage($content_without_comments, $info);
  }

  /**
   * Detects if {{ content }} is inside a Twig comment.
   *
   * Checks for both single-line and multiline commented content.
   * This is a common mistake - developers comment out the content render
   * but leave it in the template, breaking cache bubbling.
   *
   * @param string $content
   *   The template content.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function detectCommentedContent(string $content, array &$info): void {
    // Search line by line to find single-line commented content.
    $this->detectSingleLineCommentedContent($content, $info);

    // If not found on a single line, check for multiline comments.
    if (!$info['content_is_commented']) {
      $this->detectMultilineCommentedContent($content, $info);
    }
  }

  /**
   * Detects single-line commented {{ content }} patterns.
   *
   * Patterns detected:
   * - {# {{ content }} #} - standard commented content
   * - {#{ content }#} - shorthand comment (# inside braces)
   *
   * @param string $content
   *   The template content.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function detectSingleLineCommentedContent(string $content, array &$info): void {
    $lines = explode("\n", $content);
    foreach ($lines as $line_num => $line) {
      // Pattern 1: {# ... {{ content }} ... #}.
      if (preg_match('/\{#.*\{\{\s*content\s*(\|[^}]*)?\}\}.*#\}/', $line)) {
        $info['content_is_commented'] = TRUE;
        $info['content_commented_line'] = $line_num + 1;
        return;
      }
      // Pattern 2: {#{ content }#} - shorthand where # is placed inside braces.
      if (preg_match('/\{#\{\s*content\s*(\|[^}]*)?\}#\}/', $line)) {
        $info['content_is_commented'] = TRUE;
        $info['content_commented_line'] = $line_num + 1;
        return;
      }
    }
  }

  /**
   * Detects multiline commented {{ content }} patterns.
   *
   * Also distinguishes between documentation comments (starting on line 1)
   * and commented-out code (starting after line 1).
   *
   * @param string $content
   *   The template content.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function detectMultilineCommentedContent(string $content, array &$info): void {
    $multiline_patterns = [
      // {# {{ content }} #}
      '/\{#.*?\{\{\s*content\s*(\|[^}]*)?\}\}.*?#\}/s',
      // {#{ content }#}
      '/\{#\{\s*content\s*(\|[^}]*)?\}#\}/s',
    ];

    foreach ($multiline_patterns as $pattern) {
      if (!preg_match($pattern, $content, $matches, PREG_OFFSET_CAPTURE)) {
        continue;
      }

      // Calculate the line number where the comment starts.
      $offset = $matches[0][1];
      $comment_start_line = substr_count(substr($content, 0, $offset), "\n") + 1;

      if ($comment_start_line === 1) {
        // Comment starts on line 1 - this is documentation.
        // The documentation mentions {{ content }}, so if the actual code
        // doesn't use it, we should flag it as missing.
        $info['content_in_documentation'] = TRUE;
      }
      else {
        // Comment starts after line 1 - this is commented-out code.
        $info['content_is_commented'] = TRUE;
        $info['content_commented_line'] = $comment_start_line;
      }
      return;
    }
  }

  /**
   * Detects content variable usage patterns in uncommented template code.
   *
   * Checks for {{ content }}, {{ content|without(...) }},
   * {{ content|cache_metadata }}, and individual field access.
   *
   * @param string $content_without_comments
   *   The template content with Twig comments stripped.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function detectContentVariableUsage(string $content_without_comments, array &$info): void {
    // Check for {{ content }} - full render with cache bubbling.
    if (preg_match('/\{\{\s*content\s*\}\}/', $content_without_comments)) {
      $info['uses_full_content'] = TRUE;
    }

    // Check for {{ content|without(...) }} - also valid for bubbling.
    if (preg_match('/\{\{\s*content\s*\|\s*without\s*\(/i', $content_without_comments)) {
      $info['uses_content_without'] = TRUE;
      $info['uses_full_content'] = TRUE;

      // Extract fields in without() clause.
      if (preg_match_all('/without\s*\([^)]*[\'"]([a-z_][a-z0-9_]*)[\'"]/', $content_without_comments, $matches)) {
        $info['fields_in_without'] = array_unique($matches[1]);
      }
    }

    // Check for {{ content|cache_metadata }} - twig_tweak
    // filter for cache bubbling.
    // This ensures cache metadata bubbles correctly
    // without rendering the content.
    if (preg_match('/\{\{\s*content\s*\|\s*cache_metadata\s*\}\}/i', $content_without_comments)) {
      $info['uses_cache_metadata'] = TRUE;
      $info['uses_full_content'] = TRUE;
    }

    // A template that hands content to another template or component (a base
    // theme or SDC component that renders it) renders it too.
    if ($this->passesContentToTemplate($content_without_comments)) {
      $info['uses_full_content'] = TRUE;
    }

    // Check for individual field access without full content.
    if (preg_match('/\{\{[^}]*content\.[a-z_][a-z0-9_]*/', $content_without_comments)) {
      $info['uses_individual_fields'] = TRUE;
    }
  }

  /**
   * Checks whether a template passes the content variable to another one.
   *
   * Twig passes the whole context, content included, to extended templates,
   * and to included and embedded ones unless "only" or with_context = false
   * is used; then content is passed only when it is given explicitly.
   *
   * @param string $content_without_comments
   *   The template content with Twig comments stripped.
   *
   * @return bool
   *   TRUE if another template receives the content variable.
   */
  protected function passesContentToTemplate(string $content_without_comments): bool {
    if (preg_match('/\{%-?\s*extends\s/', $content_without_comments)) {
      return TRUE;
    }
    $content_given = static fn (string $arguments): bool => (bool) preg_match('/(?<![\w.])content(?![\w.])(?!\s*:)/', $arguments);
    // {% include %} and {% embed %} tags.
    preg_match_all('/\{%-?\s*(?:include|embed)\s(.*?)-?%\}/s', $content_without_comments, $tags);
    foreach ($tags[1] as $arguments) {
      if (!preg_match('/\bonly\s*$/', trim($arguments)) || $content_given($arguments)) {
        return TRUE;
      }
    }
    // The include() function.
    preg_match_all('/\binclude\s*\((.*?)\)\s*-?\}\}/s', $content_without_comments, $calls);
    foreach ($calls[1] as $arguments) {
      if (!preg_match('/with_context\s*=\s*false|,\s*false\s*$/i', trim($arguments)) || $content_given($arguments)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Extracts fields used in template.
   *
   * @param string $content
   *   The template content.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function extractFieldsUsed(string $content, array &$info): void {
    // Strip Twig comments to avoid counting fields that are only in comments.
    $content_without_comments = preg_replace('/\{#.*?#\}/s', '', $content) ?? $content;

    $fields = [];

    // Pattern 1: {{ content.field_name }}.
    if (preg_match_all('/\{\{\s*content\.([a-z_][a-z0-9_]*)\s*[|}]/', $content_without_comments, $matches)) {
      $fields = array_merge($fields, $matches[1]);
    }

    // Pattern 2: content.field_name in conditions/loops.
    if (preg_match_all('/content\.([a-z_][a-z0-9_]*)/', $content_without_comments, $matches)) {
      $fields = array_merge($fields, $matches[1]);
    }

    // Pattern 3: {{ field_name }} (direct field variable).
    if (preg_match_all('/\{\{\s*([a-z_][a-z0-9_]*)\s*[|}]/', $content_without_comments, $matches)) {
      foreach ($matches[1] as $field) {
        if (str_starts_with($field, 'field_')) {
          $fields[] = $field;
        }
      }
    }

    // Filter out common Drupal variables.
    $fields = array_filter($fields, function ($field) {
      return !in_array($field, self::COMMON_DRUPAL_VARIABLES, TRUE);
    });

    $info['fields_used'] = array_unique($fields);
  }

  /**
   * Detects anti-patterns in template content.
   *
   * @param string $content
   *   The template content.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function detectAntiPatterns(string $content, array &$info): void {
    $lines = explode("
", $content);

    // Blank out comments before scanning so anti-patterns that only appear
    // inside a comment are never flagged. This applies to every pattern (not
    // just debug helpers). Newlines are preserved, so the scannable lines stay
    // aligned with $lines, which is kept for the displayed code context.
    $scannable = $this->stripComments($content);
    $scan_lines = explode("
", $scannable);
    $compiled_patterns = $this->getCompiledPatterns();
    $file = $info['file'] ?? '';

    foreach ($scan_lines as $line_num => $line) {
      foreach ($compiled_patterns as $pattern_id => $pattern_config) {
        $this->processPatternForLine(
          $line,
          $line_num,
          $lines,
          $pattern_id,
          $pattern_config,
          $file,
          $info,
        );
      }
    }

    // Check for N+1 problem: Twig Tweak functions inside {% for %} loops.
    $this->detectNplusOneInLoops($scannable, $lines, $info);

    // Check for missing documentation comment at the start of the file.
    $this->detectMissingDocumentation($content, $info);
  }

  /**
   * Blanks out comments so they are ignored when scanning for anti-patterns.
   *
   * Removes both Twig comments ({# ... #}, single or multi-line) and docblock
   * comment lines (file header lines starting with '*'). Comment characters are
   * replaced rather than deleted so newlines are kept and line numbers do not
   * shift, keeping reported locations accurate.
   *
   * @param string $content
   *   The raw template content.
   *
   * @return string
   *   The content with all comments blanked out.
   */
  protected function stripComments(string $content): string {
    // Blank {# ... #} comments, keeping newlines so line numbers are stable.
    $content = preg_replace_callback(
      '/\{#.*?#\}/s',
      static fn(array $matches): string => (string) preg_replace('/[^\n]/', ' ', $matches[0]),
      $content,
    ) ?? $content;

    // Blank docblock comment lines such as " * Use kint: {{ kint() }}". Covers
    // header comments even when their block is not closed with #}.
    return (string) preg_replace('/^[ \t]*\*.*/m', '', $content);
  }

  /**
   * Processes a single pattern against a line.
   *
   * @param string $line
   *   The current line content.
   * @param int $line_num
   *   The line number (0-indexed).
   * @param list<string> $lines
   *   All lines in the file.
   * @param string $pattern_id
   *   The pattern identifier.
   * @param array<string, mixed> $pattern_config
   *   The pattern configuration.
   * @param string $file
   *   The file path.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function processPatternForLine(
    string $line,
    int $line_num,
    array $lines,
    string $pattern_id,
    array $pattern_config,
    string $file,
    array &$info,
  ): void {
    // Skip patterns that are NULL (detected programmatically, not by regex).
    if ($pattern_config['pattern'] === NULL) {
      return;
    }

    // Check file exclusions first.
    if ($this->shouldSkipFile($file, $pattern_config)) {
      return;
    }

    if (!preg_match($pattern_config['pattern'], $line)) {
      return;
    }

    // Check content exclusions.
    if ($this->shouldSkipContent($line, $pattern_config)) {
      return;
    }

    // Extract code context around the issue.
    $code_context = $this->extractCodeContext($lines, $line_num + 1);

    $info['anti_patterns'][] = [
      'pattern' => $pattern_id,
      'line' => $line_num + 1,
      'code' => $pattern_config['code'],
      'message' => $pattern_config['message'],
      'severity' => $pattern_config['severity'],
      'code_context' => $code_context,
    ];
  }

  /**
   * Checks if a file should be skipped based on exclusion patterns.
   *
   * @param string $file
   *   The file path.
   * @param array<string, mixed> $pattern_config
   *   The pattern configuration.
   *
   * @return bool
   *   TRUE if the file should be skipped.
   */
  protected function shouldSkipFile(string $file, array $pattern_config): bool {
    if (empty($pattern_config['file_exclude'])) {
      return FALSE;
    }

    foreach ($pattern_config['file_exclude'] as $file_pattern) {
      if (str_contains($file, $file_pattern)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Checks if content should be skipped based on exclusion patterns.
   *
   * @param string $line
   *   The line content.
   * @param array<string, mixed> $pattern_config
   *   The pattern configuration.
   *
   * @return bool
   *   TRUE if the content should be skipped.
   */
  protected function shouldSkipContent(string $line, array $pattern_config): bool {
    if (empty($pattern_config['exclude'])) {
      return FALSE;
    }

    foreach ($pattern_config['exclude'] as $exclude) {
      if (str_contains($line, $exclude)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Detects missing documentation comment at the start of the file.
   *
   * @param string $content
   *   The full template content.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function detectMissingDocumentation(string $content, array &$info): void {
    // Skip Storybook story files - they don't need documentation.
    $file = $info['file'] ?? '';
    if (str_ends_with($file, '.stories.twig')) {
      return;
    }

    // Check if the file starts with a documentation comment.
    // Valid documentation starts with {# on the first line
    // (possibly after whitespace).
    $trimmed = ltrim($content);

    // Check if it starts with a Twig comment that looks like documentation.
    // Documentation comments typically contain @file or describe variables.
    if (!str_starts_with($trimmed, '{#')) {
      // No comment at all at the start.
      $info['anti_patterns'][] = [
        'pattern' => 'missing_documentation',
        'line' => 1,
        'code' => 'MISSING_TEMPLATE_DOCUMENTATION',
        'message' => (string) $this->t('Template file is missing documentation comment'),
        'severity' => 'notice',
        'code_context' => [],
      ];
      return;
    }

    // Has a comment, but check if it's actual documentation
    // (not just a simple comment).
    // Documentation typically contains @file, "Variables:",
    // or describes the template purpose.
    if (preg_match('/^\{#(.*?)#\}/s', $trimmed, $matches)) {
      $comment_content = $matches[1];

      // Check if it looks like proper documentation.
      $has_file_tag = str_contains($comment_content, '@file');
      $has_variables = preg_match('/variables\s*:/i', $comment_content);
      // At least some meaningful content.
      $has_description = strlen(trim($comment_content)) > 20;

      if (!$has_file_tag && !$has_variables && !$has_description) {
        $info['anti_patterns'][] = [
          'pattern' => 'incomplete_documentation',
          'line' => 1,
          'code' => 'INCOMPLETE_TEMPLATE_DOCUMENTATION',
          'message' => (string) $this->t('Template has a comment but lacks proper documentation (missing @file or variable descriptions)'),
          'severity' => 'notice',
          'code_context' => [],
        ];
      }
    }
  }

  /**
   * Detects N+1 anti-pattern: Twig Tweak functions inside for loops.
   *
   * @param string $content
   *   The full template content.
   * @param list<string> $lines
   *   Array of lines.
   * @param array<string, mixed> $info
   *   The template info array to populate.
   */
  protected function detectNplusOneInLoops(string $content, array $lines, array &$info): void {
    // Functions that cause queries when called in loops.
    $dangerous_functions = [
      'drupal_entity',
      'drupal_view',
      'drupal_block',
      'drupal_field',
      'drupal_menu',
      'drupal_form',
      'drupal_region',
    ];

    $pattern = '/(' . implode('|', $dangerous_functions) . ')\s*\(/i';

    // Find all {% for %} ... {% endfor %} blocks.
    if (preg_match_all('/\{%\s*for\b.*?%\}(.*?)\{%\s*endfor\s*%\}/is', $content, $for_matches, PREG_OFFSET_CAPTURE)) {
      foreach ($for_matches[0] as $idx => $match) {
        $for_offset = $match[1];
        $for_body = $for_matches[1][$idx][0];

        // Check if any dangerous function is called inside the loop.
        if (preg_match_all($pattern, $for_body, $func_matches, PREG_OFFSET_CAPTURE)) {
          foreach ($func_matches[0] as $func_match) {
            $function_name = $func_matches[1][0][0];
            $func_offset_in_body = $func_match[1];

            // Calculate the actual line number.
            $content_before_for = substr($content, 0, $for_offset);
            $lines_before_for = substr_count($content_before_for, "\n");

            // Find the line within the for block.
            $body_before_func = substr($for_body, 0, $func_offset_in_body);
            $lines_in_body = substr_count($body_before_func, "\n");

            // +1 for 1-indexed line numbers.
            $line_number = $lines_before_for + $lines_in_body + 1;

            $code_context = $this->extractCodeContext($lines, $line_number);

            $info['anti_patterns'][] = [
              'pattern' => 'n_plus_one_loop',
              'line' => $line_number,
              'code' => 'N_PLUS_ONE_IN_LOOP',
              'message' => $this->plainText($this->t('@function() called inside a for loop causes N+1 queries - use Views with caching or load entities in preprocess', [
                '@function' => $function_name,
              ])),
              'severity' => 'error',
              'code_context' => $code_context,
            ];
          }
        }
      }
    }
  }

  /**
   * Analyzes cache bubbling issues.
   *
   * @param array<string, array<string, mixed>> $templates
   *   The template analysis data.
   *
   * @return array<string, mixed>
   *   Analysis results.
   */
  protected function analyzeCacheBubbling(array $templates): array {
    $results = [];
    $with_content = 0;
    $without_content = 0;
    $commented_content = 0;

    foreach ($templates as $file => $info) {
      // Only check entity templates.
      if (empty($info['entity_type'])) {
        continue;
      }

      $finding = $this->analyzeCacheBubblingTemplate($file, $info);
      if ($finding === NULL) {
        if ($info['uses_full_content']) {
          $with_content++;
        }
        continue;
      }

      // Rule overrides and {# audit-ignore-file: CODE -- reason #} markers.
      foreach ($this->applyFindingOverrides([$finding['result']], (string) ($info['content'] ?? '')) as $item) {
        $results[] = $item;
        // Acknowledged findings do not lower the score.
        if ($item['severity'] === 'info') {
          continue;
        }
        match ($finding['type']) {
          'commented' => $commented_content++,
          'without' => $without_content++,
          default => NULL,
        };
      }
    }

    $counts = $this->countSeverities($results);
    $result = $this->createResult($results, $counts['error'], $counts['warning'], $counts['notice']);
    $result['stats'] = [
      'with_content' => $with_content,
      'without_content' => $without_content,
      'commented_content' => $commented_content,
    ];

    return $result;
  }

  /**
   * Analyzes a single template for cache bubbling issues.
   *
   * @param string $file
   *   The template file path.
   * @param array<string, mixed> $info
   *   The template analysis data.
   *
   * @return array<string, mixed>|null
   *   Array with 'type' and 'result' keys if an issue was found, or NULL.
   */
  private function analyzeCacheBubblingTemplate(string $file, array $info): ?array {
    return $this->checkCommentedContentRender($file, $info)
      ?? $this->checkDocumentedContentNotUsed($file, $info)
      ?? $this->checkMissingContentRender($file, $info);
  }

  /**
   * Checks if {{ content }} is commented out in a template.
   *
   * @param string $file
   *   The template file path.
   * @param array<string, mixed> $info
   *   The template analysis data.
   *
   * @return array<string, mixed>|null
   *   Issue array or NULL if not applicable.
   */
  private function checkCommentedContentRender(string $file, array $info): ?array {
    if (empty($info['content_is_commented']) || $info['uses_full_content']) {
      return NULL;
    }

    return [
      'type' => 'commented',
      'result' => $this->createResultItem(
        'error',
        'COMMENTED_CONTENT_RENDER',
        $this->t('Template @file has {{ content }} commented out - cache metadata will not bubble correctly', [
          '@file' => $info['filename'],
        ]),
        [
          'file' => $file,
          'line' => $info['content_commented_line'] ?? NULL,
          'entity_type' => $info['entity_type'],
          'bundle' => $info['bundle'],
          'view_mode' => $info['view_mode'],
          'fields_used' => $info['fields_used'] ?? [],
          'is_commented' => TRUE,
        ]
      ),
    ];
  }

  /**
   * Checks if documentation mentions {{ content }} but code doesn't use it.
   *
   * @param string $file
   *   The template file path.
   * @param array<string, mixed> $info
   *   The template analysis data.
   *
   * @return array<string, mixed>|null
   *   Issue array or NULL if not applicable.
   */
  private function checkDocumentedContentNotUsed(string $file, array $info): ?array {
    if (empty($info['content_in_documentation']) || $info['uses_full_content']) {
      return NULL;
    }

    return [
      'type' => 'without',
      'result' => $this->createResultItem(
        'error',
        'DOCUMENTED_CONTENT_NOT_USED',
        $this->t('Template @file has documentation mentioning {{ content }} but does not use it - cache metadata will not bubble correctly', [
          '@file' => $info['filename'],
        ]),
        [
          'file' => $file,
          'entity_type' => $info['entity_type'],
          'bundle' => $info['bundle'],
          'view_mode' => $info['view_mode'],
          'fields_used' => $info['fields_used'] ?? [],
          'documented_but_unused' => TRUE,
        ]
      ),
    ];
  }

  /**
   * Checks if template uses individual fields without {{ content }}.
   *
   * @param string $file
   *   The template file path.
   * @param array<string, mixed> $info
   *   The template analysis data.
   *
   * @return array<string, mixed>|null
   *   Issue array or NULL if not applicable.
   */
  private function checkMissingContentRender(string $file, array $info): ?array {
    if ($info['uses_full_content'] || !$info['uses_individual_fields']) {
      return NULL;
    }

    return [
      'type' => 'without',
      'result' => $this->createResultItem(
        'error',
        'MISSING_CONTENT_RENDER',
        $this->t('Template @file accesses fields individually without {{ content }} - cache metadata will not bubble correctly', [
          '@file' => $info['filename'],
        ]),
        [
          'file' => $file,
          'entity_type' => $info['entity_type'],
          'bundle' => $info['bundle'],
          'view_mode' => $info['view_mode'],
          'fields_used' => $info['fields_used'],
        ]
      ),
    ];
  }

  /**
   * Analyzes anti-patterns in templates.
   *
   * @param array<string, array<string, mixed>> $templates
   *   The template analysis data.
   *
   * @return array<string, mixed>
   *   Analysis results.
   */
  protected function analyzeAntiPatterns(array $templates): array {
    $results = [];
    $errors = 0;
    $warnings = 0;
    $notices = 0;

    foreach ($templates as $file => $info) {
      $items = [];
      foreach ($info['anti_patterns'] as $issue) {
        $items[] = $this->createResultItem(
          $issue['severity'],
          $issue['code'],
          $issue['message'],
          [
            'file' => $file,
            'line' => $issue['line'],
            'pattern' => $issue['pattern'],
            'code_context' => $issue['code_context'] ?? [],
          ]
        );
      }

      // Rule overrides and {# audit-ignore: CODE -- reason #} markers.
      foreach ($this->applyFindingOverrides($items, (string) ($info['content'] ?? '')) as $item) {
        $results[] = $item;
        $severity = $item['severity'];
        if ($severity === 'error') {
          $errors++;
        }
        elseif ($severity === 'warning') {
          $warnings++;
        }
        elseif ($severity === 'notice') {
          $notices++;
        }
      }
    }

    return $this->createResult($results, $errors, $warnings, $notices);
  }

  /**
   * Analyzes field synchronization between templates and view mode config.
   *
   * @param array<string, array<string, mixed>> $templates
   *   The template analysis data.
   *
   * @return array<string, mixed>
   *   Analysis results.
   */
  protected function analyzeFieldSync(array $templates): array {
    $results = [];
    $templates_analyzed = 0;
    $viewmodes_analyzed = [];

    foreach ($templates as $file => $info) {
      if (empty($info['entity_type']) || empty($info['bundle'])) {
        continue;
      }

      $view_mode = $info['view_mode'] ?? 'default';

      // Get fields configured in view mode.
      $configured_fields = $this->getViewModeFields(
        $info['entity_type'],
        $info['bundle'],
        $view_mode
      );

      if (empty($configured_fields)) {
        continue;
      }

      // Track statistics.
      $templates_analyzed++;
      $viewmode_key = "{$info['entity_type']}.{$info['bundle']}.{$view_mode}";
      $viewmodes_analyzed[$viewmode_key] = TRUE;

      // Check for fields in without() that are configured -
      // these could be disabled.
      if ($info['uses_full_content'] && !empty($info['fields_in_without'])) {
        $excludable_fields = array_intersect($info['fields_in_without'], $configured_fields);
        // Exclude fields that are also explicitly rendered in the template.
        $excludable_fields = array_diff($excludable_fields, $info['fields_used']);
        foreach ($excludable_fields as $field) {
          $results[] = $this->createResultItem(
            'warning',
            'FIELD_EXCLUDABLE_IN_VIEWMODE',
            $this->t('Field @field is excluded with without() but still configured in view mode - disable it in @entity/@bundle/@viewmode to save memory and processing', [
              '@field' => $field,
              '@entity' => $info['entity_type'],
              '@bundle' => $info['bundle'],
              '@viewmode' => $info['view_mode'] ?? 'default',
            ]),
            [
              'file' => $file,
              'field' => $field,
              'entity_type' => $info['entity_type'],
              'bundle' => $info['bundle'],
              'view_mode' => $info['view_mode'] ?? 'default',
              'type' => 'excludable',
            ]
          );
        }
        // Skip further checks for this template since it uses full content.
        continue;
      }

      // Skip if uses full content without exclusions (all fields rendered).
      if ($info['uses_full_content']) {
        continue;
      }

      $fields_used = $info['fields_used'];
      $fields_used = array_unique($fields_used);

      // Find missing fields (configured but not used in template).
      $missing_fields = array_diff($configured_fields, $fields_used);
      foreach ($missing_fields as $field) {
        $results[] = $this->createResultItem(
          'warning',
          'FIELD_CONFIGURED_NOT_USED',
          $this->t('Field @field is configured in view mode but not rendered in template - disable it in @entity/@bundle/@viewmode to save memory and processing', [
            '@field' => $field,
            '@entity' => $info['entity_type'],
            '@bundle' => $info['bundle'],
            '@viewmode' => $info['view_mode'] ?? 'default',
          ]),
          [
            'file' => $file,
            'field' => $field,
            'entity_type' => $info['entity_type'],
            'bundle' => $info['bundle'],
            'view_mode' => $info['view_mode'] ?? 'default',
            'type' => 'missing',
          ]
        );
      }

      // Find unknown fields (used in template but not configured).
      $unknown_fields = array_diff($fields_used, $configured_fields);
      // Filter to only field_* fields.
      $unknown_fields = array_filter($unknown_fields, fn($f) => str_starts_with($f, 'field_'));

      foreach ($unknown_fields as $field) {
        $results[] = $this->createResultItem(
          'notice',
          'FIELD_USED_NOT_CONFIGURED',
          $this->t('Field @field is used in template @file but not visible in view mode configuration', [
            '@field' => $field,
            '@file' => $info['filename'],
          ]),
          [
            'file' => $file,
            'field' => $field,
            'entity_type' => $info['entity_type'],
            'bundle' => $info['bundle'],
            'view_mode' => $info['view_mode'] ?? 'default',
            'type' => 'unknown',
          ]
        );
      }
    }

    // Rule overrides and {# audit-ignore-file: CODE -- reason #} markers.
    $results = $this->applyTemplateFindingOverrides($results, $templates);

    // Acknowledged findings do not lower the score.
    $types = array_count_values(array_map(
      static fn(array $item): string => (string) $item['details']['type'],
      array_filter($results, static fn(array $item): bool => $item['severity'] !== 'info'),
    ));
    $counts = $this->countSeverities($results);
    $result = $this->createResult($results, $counts['error'], $counts['warning'], $counts['notice']);
    $result['stats'] = [
      'missing' => $types['missing'] ?? 0,
      'unknown' => $types['unknown'] ?? 0,
      'excludable' => $types['excludable'] ?? 0,
      'templates_analyzed' => $templates_analyzed,
      'viewmodes_analyzed' => count($viewmodes_analyzed),
    ];

    return $result;
  }

  /**
   * Applies rule overrides and audit-ignore markers to template findings.
   *
   * @param list<array<string, mixed>> $items
   *   Result items whose details.file is a key of $templates.
   * @param array<string, array<string, mixed>> $templates
   *   The template analysis data, keyed by file.
   *
   * @return list<array<string, mixed>>
   *   The items that are not disabled, acknowledged ones marked as such.
   */
  private function applyTemplateFindingOverrides(array $items, array $templates): array {
    $by_file = [];
    foreach ($items as $item) {
      $by_file[(string) $item['details']['file']][] = $item;
    }
    $kept = [];
    foreach ($by_file as $file => $file_items) {
      array_push($kept, ...$this->applyFindingOverrides($file_items, (string) ($templates[$file]['content'] ?? '')));
    }
    return $kept;
  }

  /**
   * Counts result items by severity.
   *
   * @param list<array<string, mixed>> $items
   *   Result items.
   *
   * @return array{error: int, warning: int, notice: int}
   *   The counts; informational and acknowledged items are not counted.
   */
  private function countSeverities(array $items): array {
    $counts = ['error' => 0, 'warning' => 0, 'notice' => 0];
    foreach ($items as $item) {
      if (isset($counts[$item['severity']])) {
        $counts[$item['severity']]++;
      }
    }
    return $counts;
  }

  /**
   * Gets visible fields for a view mode.
   *
   * Like EntityViewDisplay::collectRenderDisplays(), the display of the view
   * mode is used when it exists and is enabled, and the default display
   * otherwise.
   *
   * @param string $entity_type
   *   The entity type.
   * @param string $bundle
   *   The bundle machine name.
   * @param string $view_mode
   *   The view mode machine name.
   *
   * @return list<string>
   *   Array of visible field names.
   */
  protected function getViewModeFields(string $entity_type, string $bundle, string $view_mode): array {
    $config = NULL;
    foreach (array_unique([$view_mode, 'default']) as $mode) {
      $candidate = $this->configFactory->get("core.entity_view_display.{$entity_type}.{$bundle}.{$mode}");
      if (!$candidate->isNew() && $candidate->get('status')) {
        $config = $candidate;
        break;
      }
    }

    if ($config === NULL) {
      return [];
    }

    $content = $config->get('content') ?? [];

    // Fields in 'content' are visible.
    $visible_fields = array_keys($content);

    // Filter to only field_* fields.
    return array_values(array_filter($visible_fields, fn($f) => is_string($f) && str_starts_with($f, 'field_')));
  }

  /**
   * Analyzes theme suggestion hooks in .module and .theme files.
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeThemeSuggestions(): array {
    $results = [];
    $seen = [];
    $notices = 0;

    $paths_to_scan = $this->getScanDirectories();
    $excludes = $this->getExcludePatterns();

    foreach ($paths_to_scan as $path) {
      $files = $this->findSuggestionFiles($path);

      foreach ($files as $file) {
        if ($this->isExcludedPath($file, basename($file), $excludes)) {
          continue;
        }

        $content = file_get_contents($file);
        if ($content === FALSE) {
          continue;
        }

        // Find hook_theme_suggestions_HOOK() and _alter() implementations.
        if (preg_match_all(
          '/function\s+([a-z_]+)_theme_suggestions_([a-z_]+)\s*\([^)]*\)\s*\{/i',
          $content,
          $matches,
          PREG_SET_ORDER | PREG_OFFSET_CAPTURE
        )) {
          foreach ($matches as $match) {
            $function_name = $match[1][0] . '_theme_suggestions_' . $match[2][0];
            $offset = $match[0][1];
            $line = $this->getLineNumber($content, $offset);
            $file_relative = str_replace(DRUPAL_ROOT . '/', '', $file);

            $key = $file_relative . ':' . $line;
            if (isset($seen[$key])) {
              continue;
            }
            $seen[$key] = TRUE;

            $function_body = $this->extractFunctionBody($content, $offset);
            $analysis = $this->analyzeSuggestionLogic($function_body);

            $results[] = $this->createResultItem(
              'info',
              'THEME_SUGGESTIONS_HOOK',
              $this->t('Theme suggestions hook @func', ['@func' => $function_name]),
              [
                'function' => $function_name,
                'file' => $file_relative,
                'line' => $line,
                'suggestion_lines' => $analysis['suggestion_lines'],
              ]
            );
          }
        }
      }
    }

    return $this->createResult($results, 0, 0, $notices);
  }

  /**
   * Analyzes preprocess hooks for anti-patterns like drupal_render().
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzePreprocessAntiPatterns(): array {
    $results = [];

    $paths_to_scan = $this->getScanDirectories();
    $excludes = $this->getExcludePatterns();

    foreach ($paths_to_scan as $path) {
      $files = $this->findSuggestionFiles($path);

      foreach ($files as $file) {
        if ($this->isExcludedPath($file, basename($file), $excludes)) {
          continue;
        }

        $content = file_get_contents($file);
        if ($content === FALSE) {
          continue;
        }

        $file_relative = str_replace(DRUPAL_ROOT . '/', '', $file);
        $lines = explode("\n", $content);

        $file_results = [];
        $file_errors = 0;
        $this->scanPreprocessFunctions($content, $lines, $file_relative, $file_results, $file_errors);
        // Rule overrides and // audit-ignore: CODE -- reason markers.
        array_push($results, ...$this->applyFindingOverrides($file_results, $content));
      }
    }

    $counts = $this->countSeverities($results);
    return $this->createResult($results, $counts['error'], $counts['warning'], $counts['notice']);
  }

  /**
   * Anti-pattern checks to run inside preprocess functions.
   *
   * Each entry maps a regex pattern to its result code. The messages are
   * provided by getPreprocessCheckMessage().
   */
  private const PREPROCESS_CHECKS = [
    [
      'pattern' => '/drupal_render\s*\(/i',
      'code' => 'DRUPAL_RENDER_IN_PREPROCESS',
    ],
    [
      'pattern' => '/->render\s*\(/i',
      'code' => 'RENDERER_IN_PREPROCESS',
    ],
    [
      'pattern' => '/\bkint\s*\(/i',
      'code' => 'KINT_IN_PREPROCESS',
    ],
    [
      'pattern' => '/\bdump\s*\(/i',
      'code' => 'DUMP_IN_PREPROCESS',
    ],
  ];

  /**
   * Gets the translated message for a preprocess anti-pattern check.
   *
   * @param string $code
   *   The check code from self::PREPROCESS_CHECKS.
   * @param string $function_name
   *   The preprocess function name.
   *
   * @return string
   *   The translated message.
   */
  private function getPreprocessCheckMessage(string $code, string $function_name): string {
    $args = ['@func' => $function_name];
    return (string) match ($code) {
      'DRUPAL_RENDER_IN_PREPROCESS' => $this->t('drupal_render() used in preprocess function @func - breaks render system and cache bubbling', $args),
      'RENDERER_IN_PREPROCESS' => $this->t('Renderer service render() used in preprocess function @func - breaks render system and cache bubbling', $args),
      'KINT_IN_PREPROCESS' => $this->t('Debug function kint() found in preprocess function @func - must be removed before production', $args),
      'DUMP_IN_PREPROCESS' => $this->t('Debug function dump() found in preprocess function @func - must be removed before production', $args),
      default => '',
    };
  }

  /**
   * Scans all preprocess functions in a file for anti-patterns.
   *
   * @param string $content
   *   The full file content.
   * @param list<string> $lines
   *   Lines of the file.
   * @param string $file_relative
   *   Relative file path.
   * @param list<array<string, mixed>> $results
   *   Results array (modified by reference).
   * @param int $errors
   *   Error counter (modified by reference).
   */
  private function scanPreprocessFunctions(string $content, array $lines, string $file_relative, array &$results, int &$errors): void {
    if (!preg_match_all(
      '/function\s+([a-z_]+)_preprocess_([a-z_]+)\s*\([^)]*\)\s*\{/i',
      $content,
      $matches,
      PREG_SET_ORDER | PREG_OFFSET_CAPTURE
    )) {
      return;
    }

    foreach ($matches as $match) {
      $function_name = $match[1][0] . '_preprocess_' . $match[2][0];
      $offset = $match[0][1];
      $function_line = $this->getLineNumber($content, $offset);
      $function_body = $this->extractFunctionBody($content, $offset);

      $this->checkPreprocessFunctionBody($function_body, $function_line, $function_name, $file_relative, $lines, $results, $errors);
    }
  }

  /**
   * Checks a single preprocess function body for all anti-patterns.
   *
   * @param string $function_body
   *   The function body text.
   * @param int $function_line
   *   Line number where the function starts.
   * @param string $function_name
   *   The function name.
   * @param string $file_relative
   *   Relative file path.
   * @param list<string> $lines
   *   All lines of the file.
   * @param list<array<string, mixed>> $results
   *   Results array (modified by reference).
   * @param int $errors
   *   Error counter (modified by reference).
   */
  private function checkPreprocessFunctionBody(string $function_body, int $function_line, string $function_name, string $file_relative, array $lines, array &$results, int &$errors): void {
    foreach (self::PREPROCESS_CHECKS as $check) {
      if (!preg_match_all($check['pattern'], $function_body, $check_matches, PREG_OFFSET_CAPTURE)) {
        continue;
      }

      foreach ($check_matches[0] as $check_match) {
        $match_offset = $check_match[1];
        $lines_before = substr_count(substr($function_body, 0, $match_offset), "\n");
        $line = $function_line + $lines_before;

        $code_context = $this->extractCodeContext($lines, $line);

        $results[] = $this->createResultItem(
          'error',
          $check['code'],
          $this->getPreprocessCheckMessage($check['code'], $function_name),
          [
            'function' => $function_name,
            'file' => $file_relative,
            'line' => $line,
            'code_context' => $code_context,
          ]
        );
        $errors++;
      }
    }
  }

  /**
   * Analyzes *.libraries.yml files for external library references.
   *
   * Detects CSS and JS files loaded from external CDNs or URLs which can cause:
   * - Privacy concerns (third-party tracking)
   * - Performance issues (additional DNS lookups, connection overhead)
   * - Reliability issues (CDN downtime affects your site)
   * - Security concerns (if CDN is compromised)
   *
   * @return array<string, mixed>
   *   The analysis results.
   */
  protected function analyzeExternalLibraries(): array {
    $results = [];

    $paths_to_scan = $this->getScanDirectories();
    $excludes = $this->getExcludePatterns();

    foreach ($paths_to_scan as $path) {
      $library_files = $this->findLibraryFiles($path);

      foreach ($library_files as $file) {
        if ($this->isExcludedPath($file, basename($file), $excludes)) {
          continue;
        }

        $content = file_get_contents($file);
        if ($content === FALSE) {
          continue;
        }

        $file_relative = str_replace(DRUPAL_ROOT . '/', '', $file);
        $lines = explode("\n", $content);

        $file_results = [];
        $file_warnings = 0;
        $this->parseLibraryFileForExternalAssets(
          $lines,
          $file_relative,
          $file_results,
          $file_warnings
        );
        // Rule overrides and # audit-ignore-file: CODE -- reason markers.
        array_push($results, ...$this->applyFindingOverrides($file_results, $content));
      }
    }

    $counts = $this->countSeverities($results);
    return $this->createResult($results, $counts['error'], $counts['warning'], $counts['notice']);
  }

  /**
   * Parses a single libraries.yml file for external asset references.
   *
   * @param list<string> $lines
   *   Lines of the library file.
   * @param string $file_relative
   *   Relative file path.
   * @param list<array<string, mixed>> $results
   *   Results array (modified by reference).
   * @param int $warnings
   *   Warnings counter (modified by reference).
   */
  private function parseLibraryFileForExternalAssets(array $lines, string $file_relative, array &$results, int &$warnings): void {
    $current_library = NULL;
    $external_assets = [];

    foreach ($lines as $line_num => $line) {
      // Detect library definition (no leading spaces, ends with colon).
      if (preg_match('/^([a-z0-9_-]+):\s*$/i', $line, $lib_match)) {
        if ($current_library && !empty($external_assets)) {
          $this->addExternalLibraryResult($results, $warnings, $file_relative, $current_library, $external_assets);
        }
        $current_library = $lib_match[1];
        $external_assets = [];
        continue;
      }

      $asset = $this->extractExternalAssetFromLine($line, $lines, $line_num);
      if ($asset !== NULL) {
        $external_assets[] = $asset;
      }
    }

    // Don't forget the last library.
    if ($current_library && !empty($external_assets)) {
      $this->addExternalLibraryResult($results, $warnings, $file_relative, $current_library, $external_assets);
    }
  }

  /**
   * Extracts an external asset reference from a single library file line.
   *
   * @param string $line
   *   The current line.
   * @param list<string> $lines
   *   All lines of the file.
   * @param int $line_num
   *   Current line index (0-based).
   *
   * @return array<string, mixed>|null
   *   Asset data array with url, type, and line keys, or NULL if not external.
   */
  private function extractExternalAssetFromLine(string $line, array $lines, int $line_num): ?array {
    // Skip metadata lines that don't affect frontend loading.
    $trimmed_line = trim($line);
    if (preg_match('/^(remote|url|homepage|version):\s*/i', $trimmed_line)) {
      return NULL;
    }
    // Skip if we're inside a license: block (indented under license:).
    if ($this->isInsideLicenseBlock($lines, $line_num)) {
      return NULL;
    }

    $external_patterns = ['https://', 'http://', '//'];
    foreach ($external_patterns as $pattern) {
      if (!str_contains($line, $pattern)) {
        continue;
      }
      if (preg_match('/["\']?(https?:\/\/[^\s"\']+|\/\/[^\s"\']+)["\']?/i', $line, $url_match)) {
        return [
          'url' => $url_match[1],
          'type' => $this->detectAssetType($lines, $line_num),
          'line' => $line_num + 1,
        ];
      }
      break;
    }

    return NULL;
  }

  /**
   * Adds a result item for external library assets.
   *
   * @param list<array<string, mixed>> $results
   *   Results array to add to.
   * @param int $warnings
   *   Warnings counter.
   * @param string $file
   *   The file path.
   * @param string $library
   *   The library name.
   * @param list<array<string, mixed>> $assets
   *   Array of external assets.
   */
  protected function addExternalLibraryResult(array &$results, int &$warnings, string $file, string $library, array $assets): void {
    $css_assets = array_filter($assets, fn($a) => $a['type'] === 'css');
    $js_assets = array_filter($assets, fn($a) => $a['type'] === 'js');

    $asset_summary = [];
    if (!empty($css_assets)) {
      $asset_summary[] = count($css_assets) . ' CSS';
    }
    if (!empty($js_assets)) {
      $asset_summary[] = count($js_assets) . ' JS';
    }

    $results[] = $this->createResultItem(
      'warning',
      'EXTERNAL_LIBRARY',
      $this->t('Library "@library" loads @count external assets (@summary) - consider hosting locally', [
        '@library' => $library,
        '@count' => count($assets),
        '@summary' => implode(', ', $asset_summary),
      ]),
      [
        'file' => $file,
        'library' => $library,
        'assets' => $assets,
        'css_count' => count($css_assets),
        'js_count' => count($js_assets),
        'urls' => array_column($assets, 'url'),
      ]
    );
    $warnings++;
  }

  /**
   * Detects if a line is within CSS or JS section of a libraries.yml file.
   *
   * @param list<string> $lines
   *   All lines of the file.
   * @param int $current_line
   *   Current line index.
   *
   * @return string
   *   'css', 'js', or 'unknown'.
   */
  protected function detectAssetType(array $lines, int $current_line): string {
    // Look backwards for css: or js: section header.
    for ($i = $current_line; $i >= 0; $i--) {
      $line = trim($lines[$i]);
      if (preg_match('/^css:\s*$/i', $line)) {
        return 'css';
      }
      if (preg_match('/^js:\s*$/i', $line)) {
        return 'js';
      }
      // If we hit a library definition, stop looking.
      if (preg_match('/^[a-z0-9_-]+:\s*$/i', $line)) {
        break;
      }
    }
    return 'unknown';
  }

  /**
   * Checks if the current line is inside a license: block.
   *
   * In Drupal libraries.yml, the license block looks like:
   *   license:
   *     name: MIT
   *     url: https://example.com/license
   *     gpl-compatible: true.
   *
   * These URLs are metadata and should not be flagged as external assets.
   *
   * @param list<string> $lines
   *   All lines of the file.
   * @param int $current_line
   *   Current line index.
   *
   * @return bool
   *   TRUE if inside a license block.
   */
  protected function isInsideLicenseBlock(array $lines, int $current_line): bool {
    $current_indent = strlen($lines[$current_line]) - strlen(ltrim($lines[$current_line]));

    if ($current_indent === 0) {
      return FALSE;
    }

    for ($i = $current_line - 1; $i >= 0; $i--) {
      $result = $this->checkLineForLicenseContext($lines[$i], $current_indent);
      if ($result !== NULL) {
        return $result;
      }
    }

    return FALSE;
  }

  /**
   * Checks a single line for license block context.
   *
   * @param string $line
   *   The line content.
   * @param int $current_indent
   *   The indentation level of the line being checked.
   *
   * @return bool|null
   *   TRUE if line is a license header, FALSE if a different section header,
   *   or NULL if the line is not conclusive (continue searching).
   */
  private function checkLineForLicenseContext(string $line, int $current_indent): ?bool {
    $trimmed = trim($line);

    if ($trimmed === '') {
      return NULL;
    }

    $line_indent = strlen($line) - strlen(ltrim($line));

    // Found license: at lower indent level - we're inside it.
    if ($line_indent < $current_indent && preg_match('/^license:\s*$/i', $trimmed)) {
      return TRUE;
    }

    // Found a section header at lower or equal indent - not in license.
    if ($line_indent < $current_indent && preg_match('/^[a-z0-9_-]+:\s*$/i', $trimmed)) {
      return FALSE;
    }

    // Hit a library definition (no indent) - stop looking.
    if ($line_indent === 0 && preg_match('/^[a-z0-9_-]+:\s*$/i', $trimmed)) {
      return FALSE;
    }

    return NULL;
  }

  /**
   * Finds all *.libraries.yml files in a directory.
   *
   * @param string $path
   *   The path to search.
   *
   * @return list<string>
   *   Array of file paths.
   */
  protected function findLibraryFiles(string $path): array {
    $files = [];

    if (!is_dir($path)) {
      return $files;
    }

    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
      \RecursiveIteratorIterator::LEAVES_ONLY
    );

    foreach ($iterator as $file) {
      if ($file->isFile() && str_ends_with($file->getFilename(), '.libraries.yml')) {
        $files[] = $file->getPathname();
      }
    }

    return $files;
  }

  /**
   * Gets the configured scan directories with caching.
   *
   * @return list<string>
   *   Array of absolute paths to scan.
   */
  protected function getScanDirectories(): array {
    if ($this->scanDirectories !== NULL) {
      return $this->scanDirectories;
    }

    $config = $this->configFactory->get('audit.settings');
    $scan_dirs_raw = $config->get('scan_directories') ?? '';

    $paths = [];
    $lines = $this->filterScanDirectories(array_map('trim', explode("\n", $scan_dirs_raw)));

    foreach ($lines as $line) {
      // Try relative to DRUPAL_ROOT first.
      $full_path = DRUPAL_ROOT . '/' . ltrim($line, '/');
      if (is_dir($full_path)) {
        $paths[] = $full_path;
        continue;
      }

      // Try as absolute path.
      if (is_dir($line)) {
        $paths[] = $line;
        continue;
      }

      // Try relative to project root (one level up from DRUPAL_ROOT).
      $project_path = dirname(DRUPAL_ROOT) . '/' . ltrim($line, '/');
      if (is_dir($project_path)) {
        $paths[] = $project_path;
      }
    }

    $this->scanDirectories = $paths;
    return $this->scanDirectories;
  }

  /**
   * Gets pre-compiled regex patterns for anti-pattern detection.
   *
   * Compiles the patterns once and caches them for performance.
   *
   * @return array<string, array<string, mixed>>
   *   Array of compiled pattern configurations.
   */
  protected function getCompiledPatterns(): array {
    if ($this->compiledPatterns !== NULL) {
      return $this->compiledPatterns;
    }

    $this->compiledPatterns = $this->getAntiPatterns();
    return $this->compiledPatterns;
  }

  /**
   * Finds all Twig files in a directory.
   *
   * @param string $path
   *   The directory path.
   *
   * @return list<string>
   *   Array of file paths.
   */
  protected function findTwigFiles(string $path): array {
    $files = [];

    if (!is_dir($path)) {
      return $files;
    }

    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
      if ($file->isFile() && $file->getExtension() === 'twig') {
        $files[] = $file->getPathname();
      }
    }

    return $files;
  }

  /**
   * Finds .module and .theme files in a directory.
   *
   * @param string $path
   *   The directory path.
   *
   * @return list<string>
   *   Array of file paths.
   */
  protected function findSuggestionFiles(string $path): array {
    $files = [];

    if (!is_dir($path)) {
      return $files;
    }

    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS)
    );

    foreach ($iterator as $file) {
      if (!$file->isFile()) {
        continue;
      }

      $extension = $file->getExtension();
      if (in_array($extension, ['module', 'theme', 'php'], TRUE)) {
        $files[] = $file->getPathname();
      }
    }

    return $files;
  }

  /**
   * Extracts function body from content starting at offset.
   *
   * @param string $content
   *   The file content.
   * @param int $offset
   *   The offset where the function starts.
   *
   * @return string
   *   The function body.
   */
  protected function extractFunctionBody(string $content, int $offset): string {
    $start = strpos($content, '{', $offset);
    if ($start === FALSE) {
      return '';
    }

    $depth = 1;
    $pos = $start + 1;
    $length = strlen($content);

    while ($pos < $length && $depth > 0) {
      $char = $content[$pos];
      if ($char === '{') {
        $depth++;
      }
      elseif ($char === '}') {
        $depth--;
      }
      $pos++;
    }

    return substr($content, $start, $pos - $start);
  }

  /**
   * Analyzes suggestion hook logic.
   *
   * @param string $function_body
   *   The function body.
   *
   * @return array<string, mixed>
   *   Analysis results.
   */
  protected function analyzeSuggestionLogic(string $function_body): array {
    $analysis = [
      'adds_suggestions' => FALSE,
      'suggestion_lines' => [],
    ];

    if (preg_match_all('/\$suggestions\s*\[\s*\]\s*=\s*([^;]+);/', $function_body, $matches)) {
      $analysis['adds_suggestions'] = TRUE;
      foreach ($matches[1] as $expression) {
        $analysis['suggestion_lines'][] = trim($expression);
      }
    }

    if (preg_match_all('/array_push\s*\(\s*\$suggestions\s*,\s*([^)]+)\)/', $function_body, $matches)) {
      $analysis['adds_suggestions'] = TRUE;
      foreach ($matches[1] as $expression) {
        $analysis['suggestion_lines'][] = trim($expression);
      }
    }

    return $analysis;
  }

  /**
   * Gets the line number for a given offset in content.
   *
   * @param string $content
   *   The file content.
   * @param int $offset
   *   The character offset.
   *
   * @return int
   *   The line number.
   */
  protected function getLineNumber(string $content, int $offset): int {
    return substr_count(substr($content, 0, $offset), "\n") + 1;
  }

  /**
   * Calculates scores for all factors.
   *
   * @param array<string, int> $stats
   *   Statistics array.
   * @param array<string, array<string, mixed>> $files
   *   Analysis files.
   *
   * @return array<string, array<string, mixed>>
   *   Score data with per-section scores and overall average.
   */
  protected function calculateScores(array $stats, array $files): array {
    $factors = [];
    $factors['cache_bubbling'] = $this->calculateCacheBubblingScore($stats);
    $factors['anti_patterns'] = $this->calculateAntiPatternsScore($files);
    $factors['field_optimization'] = $this->calculateFieldOptimizationScore($files);
    $factors['external_libraries'] = $this->calculateExternalLibrariesScore($files);

    return [
      'factors' => $factors,
    ];
  }

  /**
   * Calculates the cache bubbling score factor.
   *
   * Each cache bubbling error deducts 20 points (critical issue).
   *
   * @param array<string, int> $stats
   *   Statistics array with 'templates_without_content' key.
   *
   * @return array<string, mixed>
   *   Score factor array with score, weight, label, and description.
   */
  private function calculateCacheBubblingScore(array $stats): array {
    $without_content = $stats['templates_without_content'];
    $cache_score = max(0, 100 - ($without_content * 20));

    return [
      'score' => $cache_score,
      'weight' => self::SCORE_WEIGHTS['cache_bubbling'],
      'label' => (string) $this->t('Cache Bubbling'),
      'description' => $without_content === 0
        ? (string) $this->t('All entity templates use {{ content }} correctly')
        : $this->plainText($this->formatPlural($without_content, '1 error - templates with broken cache invalidation', '@count errors - templates with broken cache invalidation')),
    ];
  }

  /**
   * Calculates the anti-patterns score factor.
   *
   * Errors: -15 points, Warnings: -8 points, Notices: -3 points.
   *
   * @param array<string, array<string, mixed>> $files
   *   Analysis files with 'anti_patterns' and 'preprocess_antipatterns'.
   *
   * @return array<string, mixed>
   *   Score factor array with score, weight, label, and description.
   */
  private function calculateAntiPatternsScore(array $files): array {
    $all_antipatterns = array_merge(
      $files['anti_patterns']['results'] ?? [],
      $files['preprocess_antipatterns']['results'] ?? []
    );

    $ap_errors = count(array_filter($all_antipatterns, fn($r) => ($r['severity'] ?? '') === 'error'));
    $ap_warnings = count(array_filter($all_antipatterns, fn($r) => ($r['severity'] ?? '') === 'warning'));
    // Informational and acknowledged items are not counted.
    $ap_notices = count(array_filter($all_antipatterns, fn($r) => ($r['severity'] ?? '') === 'notice'));

    $ap_score = max(0, 100 - ($ap_errors * 15) - ($ap_warnings * 8) - ($ap_notices * 3));
    $total_antipatterns = $ap_errors + $ap_warnings + $ap_notices;

    return [
      'score' => $ap_score,
      'weight' => self::SCORE_WEIGHTS['anti_patterns'],
      'label' => (string) $this->t('Anti-Patterns'),
      'description' => $total_antipatterns === 0
        ? (string) $this->t('No anti-patterns detected')
        : $this->plainText($this->t('@errors errors, @warnings warnings, @notices notices', [
          '@errors' => $ap_errors,
          '@warnings' => $ap_warnings,
          '@notices' => $ap_notices,
        ])),
    ];
  }

  /**
   * Calculates the field optimization score factor.
   *
   * Excludable and missing fields: -5 points each.
   * Unknown fields: -2 points each.
   *
   * @param array<string, array<string, mixed>> $files
   *   Analysis files with 'field_sync' results.
   *
   * @return array<string, mixed>
   *   Score factor array with score, weight, label, and description.
   */
  private function calculateFieldOptimizationScore(array $files): array {
    // Acknowledged items are not counted.
    $field_results = array_filter($files['field_sync']['results'] ?? [], fn($r) => ($r['severity'] ?? '') !== 'info');
    $excludable_count = count(array_filter($field_results, fn($r) => ($r['details']['type'] ?? '') === 'excludable'));
    $missing_count = count(array_filter($field_results, fn($r) => ($r['details']['type'] ?? '') === 'missing'));
    $unknown_count = count(array_filter($field_results, fn($r) => ($r['details']['type'] ?? '') === 'unknown'));

    $field_score = max(0, 100 - (($excludable_count + $missing_count) * 5) - ($unknown_count * 2));
    $total_field_issues = $excludable_count + $missing_count + $unknown_count;

    return [
      'score' => $field_score,
      'weight' => self::SCORE_WEIGHTS['field_optimization'],
      'label' => (string) $this->t('Field Rendering Optimization'),
      'description' => $total_field_issues === 0
        ? (string) $this->t('All fields are properly configured and rendered')
        : $this->plainText($this->t('@warnings warnings, @notices notices', [
          '@warnings' => $excludable_count + $missing_count,
          '@notices' => $unknown_count,
        ])),
    ];
  }

  /**
   * Calculates the external libraries score factor.
   *
   * Each external library deducts 10 points, each additional asset deducts 5.
   *
   * @param array<string, array<string, mixed>> $files
   *   Analysis files with 'external_libraries' results.
   *
   * @return array<string, mixed>
   *   Score factor array with score, weight, label, and description.
   */
  private function calculateExternalLibrariesScore(array $files): array {
    // Acknowledged items are not counted.
    $external_libs_results = array_filter($files['external_libraries']['results'] ?? [], fn($r) => ($r['severity'] ?? '') !== 'info');
    $external_libs_count = count($external_libs_results);

    $total_external_assets = 0;
    foreach ($external_libs_results as $result) {
      $total_external_assets += count($result['details']['assets'] ?? []);
    }

    $asset_penalty = max(0, $total_external_assets - $external_libs_count) * 5;
    $external_score = max(0, 100 - ($external_libs_count * 10) - $asset_penalty);

    return [
      'score' => $external_score,
      'weight' => self::SCORE_WEIGHTS['external_libraries'],
      'label' => (string) $this->t('External Libraries'),
      'description' => $external_libs_count === 0
        ? (string) $this->t('All CSS/JS assets are hosted locally')
        : $this->plainText($this->formatPlural($external_libs_count, '1 library with @assets external assets', '@count libraries with @assets external assets', [
          '@assets' => $total_external_assets,
        ])),
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildCheckContent(string $check_id, array $data): array {
    $files = $data['_files'] ?? [];

    return match ($check_id) {
      'cache_bubbling' => $this->getCacheBubblingContent($files),
      'anti_patterns' => $this->getAntiPatternsContent($files),
      'field_sync' => $this->getFieldOptimizationContent($files),
      'theme_suggestions' => $this->getThemeSuggestionsContent($files),
      'preprocess_antipatterns' => $this->getPreprocessAntiPatternsContent($files),
      'external_libraries' => $this->getExternalLibrariesContent($files),
      default => [],
    };
  }

  /**
   * Gets the theme suggestions content (without section wrapper).
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the content.
   */
  protected function getThemeSuggestionsContent(array $files): array {
    $results = $files['theme_suggestions']['results'] ?? [];

    if (empty($results)) {
      return [
        'message' => $this->ui->message(
          (string) $this->t('No theme suggestion hooks detected. All templates use standard Drupal theme suggestions.'),
          'success'
        ),
      ];
    }

    $rows = [];
    foreach ($results as $item) {
      $rows[] = $this->buildThemeSuggestionRow($item);
    }

    $headers = [
      $this->ui->header((string) $this->t('Function')),
      $this->ui->header((string) $this->t('Suggestions')),
    ];

    return [
      'table' => $this->ui->table($headers, $rows),
    ];
  }

  /**
   * Builds a single table row for a theme suggestion item.
   *
   * @param array<string, mixed> $item
   *   The theme suggestion result item.
   *
   * @return array<string, mixed>
   *   A table row render array.
   */
  private function buildThemeSuggestionRow(array $item): array {
    $details = $item['details'] ?? [];

    $function_cell = $this->ui->itemName(
      $details['function'] ?? '',
      ($details['file'] ?? '') . ':' . ($details['line'] ?? '')
    );

    $suggestions_html = $this->formatSuggestionLines($details['suggestion_lines'] ?? []);

    return $this->ui->row([
      $function_cell,
      $suggestions_html,
    ]);
  }

  /**
   * Formats suggestion lines as HTML code elements.
   *
   * @param list<string> $suggestion_lines
   *   Array of suggestion line strings.
   *
   * @return string
   *   HTML string of formatted suggestion lines, or '-' if empty.
   */
  private function formatSuggestionLines(array $suggestion_lines): string {
    if (empty($suggestion_lines)) {
      return '-';
    }

    $items = [];
    foreach ($suggestion_lines as $line) {
      $items[] = '<code>' . htmlspecialchars($line, ENT_QUOTES, 'UTF-8') . '</code>';
    }

    return implode('<br>', $items);
  }

  /**
   * Gets the cache bubbling content (without section wrapper).
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the content.
   */
  protected function getCacheBubblingContent(array $files): array {
    $success_message = (string) $this->t('All entity templates correctly use {{ content }} ensuring proper cache metadata bubbling.');

    // Filter only errors.
    $errors = array_filter(
      $files['cache_bubbling']['results'] ?? [],
      fn($r) => ($r['severity'] ?? '') === 'error'
    );

    // Fix explanation parts for different error types.
    $without = $this->t("<code>{{ content|without('field_name', 'field_other') }}</code> - Renders content except specified fields");
    $set_cache = $this->t('<code>{% set _cache = content %}</code> - Captures cache metadata without any visible output');
    $cache_metadata = $this->t('<code>{{ content|cache_metadata }}</code> - From Twig Tweak module, bubbles cache only');
    $fixes = [
      'missing' => [
        'problem' => $this->t('This template accesses fields individually (e.g., <code>{{ content.field_name }}</code>) without also rendering <code>{{ content }}</code>. This causes cache metadata to not bubble correctly, potentially showing stale content.'),
        'solution' => $this->t("Add <code>{{ content }}</code> somewhere in your template. If you don't want to render all fields, use:"),
        [
          'items' => [
            $without,
            $this->t('<code>{% set _cache = content %}{{ content.field_specific }}</code> - Captures cache metadata without rendering'),
            $cache_metadata,
          ],
        ],
      ],
      'commented' => [
        'problem' => $this->t('This template has <code>{{ content }}</code> but it is commented out with <code>{# ... #}</code>. Commented code is not executed, so cache metadata will not bubble correctly. This is a common mistake when debugging templates.'),
        'solution' => $this->t('Uncomment the <code>{{ content }}</code> line by removing the <code>{#</code> and <code>#}</code> around it. If you need to hide the visual output but still bubble cache metadata, use one of these alternatives:'),
        ['items' => [$without, $set_cache, $cache_metadata]],
      ],
      'documented' => [
        'problem' => $this->t("This template has standard Drupal documentation explaining how to use <code>{{ content }}</code>, but the actual template code does not use it. This means the cache metadata from the entity's render array will not bubble up correctly."),
        'solution' => $this->t('Add <code>{{ content }}</code> to render all fields, or use one of these alternatives:'),
        ['items' => [$without, $set_cache, $cache_metadata]],
      ],
    ];

    return $this->ui->buildIssueListFromResults(
      $errors,
      $success_message,
      function (array $item, $ui) use ($fixes): array {
        return $this->formatCacheBubblingIssue($item, $ui, $fixes);
      }
    );
  }

  /**
   * Formats a single cache bubbling issue for the issue list.
   *
   * @param array<string, mixed> $item
   *   The result item.
   * @param mixed $ui
   *   The UI component builder.
   * @param array<string, array<int|string, mixed>> $fixes
   *   Map of fix type => explanation parts.
   *
   * @return array<string, mixed>
   *   Formatted issue data.
   */
  private function formatCacheBubblingIssue(array $item, $ui, array $fixes): array {
    $details = $item['details'] ?? [];
    $file = $details['file'] ?? '';
    [$label, $fix] = $this->getCacheBubblingLabelAndFix($details, $fixes);

    $issue = [
      'severity' => 'error',
      'code' => $item['code'] ?? 'MISSING_CONTENT_RENDER',
      'label' => $label,
      'file' => $file,
      'line' => $details['line'] ?? NULL,
      'description' => $this->ui->explanation($fix),
      'code_snippet' => $ui->buildIssueCodeSnippet($details, 'error'),
      'tags' => ['cache', 'performance'],
    ];

    $module_data = $this->buildModuleCustomData($file);
    if ($module_data !== []) {
      $issue['custom_data'] = $module_data;
    }

    return $issue;
  }

  /**
   * Gets the label and fix description for a cache bubbling issue.
   *
   * @param array<string, mixed> $details
   *   The issue details.
   * @param array<string, array<int|string, mixed>> $fixes
   *   Map of fix type => explanation parts.
   *
   * @return array{string, array<int|string, mixed>}
   *   A two-element array: [label, explanation parts].
   */
  private function getCacheBubblingLabelAndFix(array $details, array $fixes): array {
    if (!empty($details['is_commented'])) {
      return [(string) $this->t('Template has {{ content }} commented out'), $fixes['commented']];
    }

    if (!empty($details['documented_but_unused'])) {
      return [
        (string) $this->t('Template documentation mentions {{ content }} but code does not use it'),
        $fixes['documented'],
      ];
    }

    return [(string) $this->t('Template accesses fields without {{ content }}'), $fixes['missing']];
  }

  /**
   * Gets the anti-patterns content (without section wrapper).
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the content.
   */
  protected function getAntiPatternsContent(array $files): array {
    $all_antipatterns = $this->collectAntiPatterns($files);
    $this->sortBySeverity($all_antipatterns);

    return $this->ui->buildIssueListFromResults(
      $all_antipatterns,
      (string) $this->t('No anti-patterns detected in Twig templates or preprocess hooks. Your code follows best practices.'),
      function (array $item, $ui): array {
        return $this->buildAntiPatternItem($item, $ui);
      }
    );
  }

  /**
   * Collects anti-patterns from all sources.
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return list<array<string, mixed>>
   *   Merged array of all anti-patterns.
   */
  protected function collectAntiPatterns(array $files): array {
    /** @var list<array<string, mixed>> $anti_patterns */
    $anti_patterns = $files['anti_patterns']['results'] ?? [];
    /** @var list<array<string, mixed>> $preprocess_antipatterns */
    $preprocess_antipatterns = $files['preprocess_antipatterns']['results'] ?? [];
    return array_merge($anti_patterns, $preprocess_antipatterns);
  }

  /**
   * Sorts anti-patterns by severity.
   *
   * @param list<array<string, mixed>> $antipatterns
   *   The anti-patterns array to sort (passed by reference).
   */
  protected function sortBySeverity(array &$antipatterns): void {
    $severity_order = ['error' => 0, 'warning' => 1, 'notice' => 2, 'info' => 3];
    usort($antipatterns, function ($a, $b) use ($severity_order) {
      $sev_a = $severity_order[$a['severity'] ?? 'info'] ?? 3;
      $sev_b = $severity_order[$b['severity'] ?? 'info'] ?? 3;
      return $sev_a <=> $sev_b;
    });
  }

  /**
   * Builds an anti-pattern item for display.
   *
   * @param array<string, mixed> $item
   *   The anti-pattern item data.
   * @param mixed $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The formatted anti-pattern item.
   */
  protected function buildAntiPatternItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $code = $item['code'] ?? '';
    $sev = $item['severity'] ?? 'info';
    $file = $details['file'] ?? '';

    $issue = [
      'severity' => $ui->normalizeSeverity($sev),
      'code' => $code,
      'label' => $item['message'] ?? '',
      'file' => $file,
      'line' => $details['line'] ?? NULL,
      'description' => ($fix = $this->getAntiPatternFix($code)) ? $this->ui->explanation($fix) : NULL,
      'code_snippet' => $ui->buildIssueCodeSnippet($details, $sev),
      'tags' => $this->getAntiPatternTags($code),
    ];

    $module_data = $this->buildModuleCustomData($file);
    if ($module_data !== []) {
      $issue['custom_data'] = $module_data;
    }

    return $issue;
  }

  /**
   * Gets the preprocess anti-patterns content (without section wrapper).
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the content.
   */
  protected function getPreprocessAntiPatternsContent(array $files): array {
    return $this->ui->buildIssueListFromResults(
      $files['preprocess_antipatterns']['results'] ?? [],
      (string) $this->t('No anti-patterns detected in preprocess hooks.'),
      function (array $item, $ui): array {
        return $this->buildPreprocessAntiPatternItem($item, $ui);
      }
    );
  }

  /**
   * Builds a single preprocess anti-pattern issue item.
   *
   * @param array<string, mixed> $item
   *   The result item data.
   * @param mixed $ui
   *   The UI component builder.
   *
   * @return array<string, mixed>
   *   The formatted issue item array.
   */
  private function buildPreprocessAntiPatternItem(array $item, $ui): array {
    $details = $item['details'] ?? [];
    $code = $item['code'] ?? 'PREPROCESS_ANTIPATTERN';
    $function = $details['function'] ?? '';
    $severity = $item['severity'] ?? 'warning';
    $file = $details['file'] ?? '';

    $fix = $this->getPreprocessAntiPatternFix($code, $function);
    $label = $this->buildPreprocessAntiPatternLabel($item, $function);

    $issue = [
      'severity' => $ui->normalizeSeverity($severity),
      'code' => $code,
      'label' => $label,
      'file' => $file,
      'line' => $details['line'] ?? NULL,
      'description' => $this->ui->explanation($fix),
      'code_snippet' => $ui->buildIssueCodeSnippet($details, $severity),
      'tags' => $this->getAntiPatternTags($code),
    ];

    $module_data = $this->buildModuleCustomData($file);
    if ($module_data !== []) {
      $issue['custom_data'] = $module_data;
    }

    return $issue;
  }

  /**
   * Gets the fix description for a preprocess anti-pattern.
   *
   * @param string $code
   *   The anti-pattern code.
   * @param string $function
   *   The preprocess function name.
   *
   * @return array<int|string, mixed>
   *   The fix explanation parts.
   */
  private function getPreprocessAntiPatternFix(string $code, string $function): array {
    $fix = $this->getAntiPatternFix($code);
    if ($fix) {
      return $fix;
    }

    return [
      'problem' => $this->t('Anti-pattern detected in preprocess function <code>@function</code>.', ['@function' => $function]),
      'solution' => $this->t('Move this logic to a service or use proper dependency injection. Avoid debug functions and direct rendering in preprocess hooks.'),
    ];
  }

  /**
   * Builds the label for a preprocess anti-pattern issue.
   *
   * @param array<string, mixed> $item
   *   The result item data.
   * @param string $function
   *   The preprocess function name.
   *
   * @return string
   *   The formatted label string.
   */
  private function buildPreprocessAntiPatternLabel(array $item, string $function): string {
    $label = $item['message'] ?? (string) $this->t('Anti-pattern in preprocess');
    if ($function) {
      $label = $function . ': ' . $label;
    }

    return $label;
  }

  /**
   * Gets the field optimization content (without section wrapper).
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the content.
   */
  protected function getFieldOptimizationContent(array $files): array {
    $results = $files['field_sync']['results'] ?? [];

    // Sort results by type for ordered display:
    // excludable -> missing -> unknown.
    $type_order = ['excludable' => 0, 'missing' => 1, 'unknown' => 2];
    usort($results, function ($a, $b) use ($type_order) {
      $type_a = $a['details']['type'] ?? 'unknown';
      $type_b = $b['details']['type'] ?? 'unknown';
      return ($type_order[$type_a] ?? 3) <=> ($type_order[$type_b] ?? 3);
    });

    $fixes = $this->getFieldOptimizationFixes();

    return $this->ui->buildIssueListFromResults(
      $results,
      (string) $this->t('All fields are properly configured in view modes and rendered in templates.'),
      function (array $item, $ui) use ($fixes): array {
        return $this->buildFieldOptimizationItem($item, $fixes);
      }
    );
  }

  /**
   * Returns fix descriptions for field optimization issue types.
   *
   * @return array<string, array<int|string, mixed>>
   *   Associative array of type => fix explanation parts.
   */
  private function getFieldOptimizationFixes(): array {
    return [
      'excludable' => [
        'problem' => $this->t('This field is configured to display in the view mode but is not rendered in the template. The field data is being loaded unnecessarily, impacting performance.'),
        'solution' => $this->t('Go to Structure > Content types > [Bundle] > Manage display > [View Mode] and disable this field (set it to "Hidden"). This prevents Drupal from loading the field data when it won\'t be displayed.'),
      ],
      'missing' => [
        'problem' => $this->t("This field is enabled in the view mode but the template doesn't render <code>{{ content }}</code> or the specific field. The field may not appear on the page."),
        'solution' => $this->t('Either:'),
        [
          'items' => [
            $this->t('Add <code>{{ content.field_name }}</code> to the template to render the field'),
            $this->t("Or disable the field in the view mode if it's not needed"),
          ],
        ],
      ],
      'unknown' => [
        [
          'label' => $this->t('Info:'),
          'text' => $this->t("This field is referenced in the template (e.g., <code>{{ content.field_name }}</code>) but is not configured in the view mode, or the field doesn't exist."),
        ],
        'recommendation' => $this->t('Either:'),
        [
          'items' => [
            $this->t('Enable the field in the view mode configuration'),
            $this->t('Remove the reference from the template if the field is no longer needed'),
            $this->t('Check if the field name is correct'),
          ],
        ],
      ],
    ];
  }

  /**
   * Builds a single field optimization issue item.
   *
   * @param array<string, mixed> $item
   *   The result item data.
   * @param array<string, array<int|string, mixed>> $fixes
   *   The fix explanation parts keyed by type.
   *
   * @return array<string, mixed>
   *   The formatted issue item array.
   */
  private function buildFieldOptimizationItem(array $item, array $fixes): array {
    $details = $item['details'] ?? [];
    $type = $details['type'] ?? 'unknown';
    $field = $details['field'] ?? '';
    $file = $details['file'] ?? '';
    $context = ($details['entity_type'] ?? '') . '/' . ($details['bundle'] ?? '') . '/' . ($details['view_mode'] ?? '');

    // Map type to severity, code, and label.
    $label_args = ['@field' => $field, '@context' => $context];
    $config = match ($type) {
      'excludable' => [
        'severity' => 'warning',
        'code' => 'FIELD_EXCLUDABLE',
        'label' => $this->t('Field "@field" is configured but not rendered (@context)', $label_args),
        'tags' => ['performance'],
      ],
      'missing' => [
        'severity' => 'warning',
        'code' => 'FIELD_MISSING',
        'label' => $this->t('Field "@field" is not rendered in template (@context)', $label_args),
        'tags' => ['maintainability'],
      ],
      default => [
        'severity' => 'notice',
        'code' => 'FIELD_UNKNOWN',
        'label' => $this->t('Field "@field" used in template but not configured (@context)', $label_args),
        'tags' => ['maintainability'],
      ],
    };

    $issue = [
      'severity' => $config['severity'],
      'code' => $config['code'],
      'label' => $config['label'],
      'file' => $file,
      'line' => NULL,
      'description' => $this->ui->explanation($fixes[$type] ?? []),
      'code_snippet' => NULL,
      'tags' => $config['tags'],
    ];

    $module_data = $this->buildModuleCustomData($file);
    if ($module_data !== []) {
      $issue['custom_data'] = $module_data;
    }

    return $issue;
  }

  /**
   * Gets the external libraries content (without section wrapper).
   *
   * @param array<string, array<string, mixed>> $files
   *   The analysis files data.
   *
   * @return array<string, mixed>
   *   Render array for the content.
   */
  protected function getExternalLibrariesContent(array $files): array {
    $fix = [
      'problem' => $this->t('External libraries loaded from CDNs can cause:'),
      [
        'details' => [
          [
            'label' => $this->t('Privacy concerns:'),
            'value' => $this->t('Third-party tracking and data collection'),
          ],
          [
            'label' => $this->t('Performance issues:'),
            'value' => $this->t('Additional DNS lookups and potential latency'),
          ],
          [
            'label' => $this->t('Reliability problems:'),
            'value' => $this->t('CDN downtime affects your site'),
          ],
          [
            'label' => $this->t('Security risks:'),
            'value' => $this->t('Compromised CDNs can inject malicious code'),
          ],
        ],
      ],
      'solution' => $this->t("Download external assets and host them locally. Use npm/yarn with a build process, or manually download files to your theme's assets folder and update the library definition."),
    ];

    return $this->ui->buildIssueListFromResults(
      $files['external_libraries']['results'] ?? [],
      (string) $this->t('All CSS and JS assets are hosted locally. No external CDN dependencies detected.'),
      function (array $item, $ui) use ($fix): array {
        $details = $item['details'] ?? [];
        $library = $details['library'] ?? '';
        $file = $details['file'] ?? '';
        $assets = $details['assets'] ?? [];

        $issue = [
          'severity' => 'warning',
          'code' => 'EXTERNAL_LIBRARY',
          'label' => $this->buildExternalLibraryLabel($library, $assets),
          'file' => $file,
          'line' => NULL,
          'description' => $this->ui->explanation($fix),
          'code_snippet' => NULL,
          'tags' => ['privacy', 'security', 'reliability', 'performance'],
        ];

        $module_name = $this->extractModuleOrThemeFromPath($file);
        if ($module_name !== '') {
          $issue['custom_data'] = ['module' => $module_name];
        }

        return $issue;
      }
    );
  }

  /**
   * Builds the label for an external library issue.
   *
   * @param string $library
   *   The library name.
   * @param list<array<string, mixed>> $assets
   *   The list of external assets.
   *
   * @return string
   *   The formatted label string.
   */
  private function buildExternalLibraryLabel(string $library, array $assets): string {
    $asset_count = count($assets);
    $urls_text = $this->buildAssetUrlsSample($assets);

    if ($urls_text) {
      return $this->plainText($this->formatPlural($asset_count, 'Library "@library" loads 1 external asset: @urls', 'Library "@library" loads @count external assets: @urls', [
        '@library' => $library,
        '@urls' => $urls_text,
      ]));
    }

    return $this->plainText($this->formatPlural($asset_count, 'Library "@library" loads 1 external asset', 'Library "@library" loads @count external assets', [
      '@library' => $library,
    ]));
  }

  /**
   * Builds a sample text of asset URLs (first 2 domains).
   *
   * @param list<array<string, mixed>> $assets
   *   The list of external assets.
   *
   * @return string
   *   Comma-separated domain names with overflow indicator.
   */
  private function buildAssetUrlsSample(array $assets): string {
    $asset_count = count($assets);
    $urls_sample = [];
    foreach (array_slice($assets, 0, 2) as $asset) {
      $url = $asset['url'] ?? '';
      $parsed = parse_url($url);
      $domain = $parsed['host'] ?? $url;
      $urls_sample[] = $domain;
    }
    $urls_text = implode(', ', $urls_sample);
    if ($asset_count > 2) {
      $urls_text .= ' ' . $this->formatPlural($asset_count - 2, '+1 more', '+@count more');
    }

    return $urls_text;
  }

  /**
   * Anti-patterns indexed by code for O(1) lookup, kept by this instance.
   *
   * The texts are translated, so they are not shared between instances that
   * may run in different languages within one process.
   *
   * @var array<string, array<string, mixed>>|null
   */
  protected ?array $antiPatternsByCode = NULL;

  /**
   * Gets anti-patterns indexed by code for fast lookup.
   *
   * @return array<string, array<string, mixed>>
   *   Anti-patterns array keyed by code.
   */
  protected function getAntiPatternsByCode(): array {
    if ($this->antiPatternsByCode === NULL) {
      $this->antiPatternsByCode = [];
      foreach ($this->getAntiPatterns() as $pattern) {
        $this->antiPatternsByCode[$pattern['code']] = $pattern;
      }
    }
    return $this->antiPatternsByCode;
  }

  /**
   * Gets the fix description for an anti-pattern code.
   *
   * @param string $code
   *   The anti-pattern code (e.g., 'KINT_IN_TWIG').
   *
   * @return array<int|string, mixed>|null
   *   The fix explanation parts, or NULL if not found.
   */
  protected function getAntiPatternFix(string $code): ?array {
    return $this->getAntiPatternsByCode()[$code]['fix'] ?? NULL;
  }

  /**
   * Gets the classification tags for an anti-pattern code.
   *
   * @param string $code
   *   The anti-pattern code (e.g., 'KINT_IN_TWIG').
   *
   * @return list<string>
   *   Array of tags, or empty array if not found.
   */
  protected function getAntiPatternTags(string $code): array {
    return $this->getAntiPatternsByCode()[$code]['tags'] ?? [];
  }

}
