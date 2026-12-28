<?php

declare(strict_types=1);

namespace Drupal\aim\Form;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\aim\Service\AimSettings;

/**
 * Settings form for aim's models, thresholds, prompts and logging.
 *
 * Everything here was once hardcoded in the memory manager, with no admin
 * path to change it without a code deploy. The structured-output JSON
 * schemas (decision/scope enums) stay code-defined in
 * AimConsolidationService and AimRememberService: only the prose
 * instructions around them are editable
 * here, since the schema shape is parsed by PHP downstream and isn't safe
 * to hand to a text field.
 *
 * Most elements carry a #config_target, so ConfigFormBase loads the
 * default value, validates the submitted value against aim.schema.yml's
 * constraints (the 0..1 Range on each distance threshold), and saves it.
 * The Models tab is the exception: its provider pickers are built and
 * saved by submitForm() into the nested `activities` map,
 * `grounding_mode` and `time_check_mode`. validateForm() adds the checks
 * the schema can't express: the cross-field ordering of the two
 * thresholds, and the placeholder tokens each prompt must keep.
 */
final class AimSettingsForm extends ConfigFormBase {

  use AutowireTrait;

  /**
   * Constructs an AimSettingsForm.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typedConfigManager
   *   The typed config manager.
   * @param \Drupal\aim\Service\AimSettings $settings
   *   The settings reader, asked for the site default chat provider.
   */
  public function __construct(
    ConfigFactoryInterface $configFactory,
    TypedConfigManagerInterface $typedConfigManager,
    protected AimSettings $settings,
  ) {
    parent::__construct($configFactory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'aim_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['aim.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['settings_tabs'] = [
      '#type' => 'vertical_tabs',
      '#default_tab' => 'edit-models',
    ];

    $form['models'] = [
      '#type' => 'details',
      '#group' => 'settings_tabs',
      '#title' => $this->t('Models'),
      '#description' => $this->t('The backend and model each activity uses. Chat default follows the site-wide default chat provider; a decision backend needs an explicit model.'),
      '#open' => TRUE,
      '#tree' => TRUE,
    ];
    $activities = [
      'extraction' => [
        $this->t('Extraction'),
        $this->t('Turns text into candidate facts.'),
      ],
      'consolidation' => [
        $this->t('Consolidation classifier'),
        $this->t('Classifies ambiguous pairs as ADD/UPDATE/NOOP.'),
      ],
      'verifier' => [
        $this->t('Merge verifier'),
        $this->t('Checks a merged text keeps every detail of both inputs. Default uses the consolidation model; a different model can check the first.'),
      ],
      'grounding' => [
        $this->t('Grounded check'),
        $this->t('Checks, when a fact is written, that the text it came from states it (ADR-0037), and asks whether it is only true for a date or period (ADR-0057). Decision models only. The source text is sent to this model and never stored.'),
      ],
    ];
    $config = $this->config('aim.settings');
    foreach ($activities as $activity => [$title, $description]) {
      $choice = $config->get('activities.' . $activity) ?? [];
      $backend = ($choice['backend'] ?? 'chat') === 'decision' ? 'decision' : 'chat';
      $default_value = [
        'provider' => $choice['provider'] ?? '',
        'model' => $choice['model'] ?? '',
        'use_default' => empty($choice['provider']),
      ];
      $form['models'][$activity] = [
        '#type' => 'fieldset',
        '#title' => $title,
        '#description' => $description,
      ];
      $selector = ':input[name="models[' . $activity . '][backend]"]';
      if ($activity === 'grounding') {
        $form['models'][$activity]['decision'] = [
          '#type' => 'ai_provider_configuration',
          '#title' => $this->t('Decision model'),
          '#operation_type' => 'decision',
          '#advanced_config' => FALSE,
          '#default_provider_allowed' => FALSE,
          '#default_value' => $default_value,
        ];
        $form['models'][$activity]['threshold'] = [
          '#type' => 'number',
          '#title' => $this->t('Grounded threshold'),
          '#description' => $this->t('A fact counts as grounded when the score is at or above this value. Model-specific: calibrate with the grounding task in the aim_benchmark eval script (hosted Jev split cleanly at about 0.76 on a 44-item set, tuned on that set).'),
          '#default_value' => $choice['threshold'] ?? NULL,
          '#min' => 0,
          '#max' => 1,
          '#step' => 0.01,
        ];
        $form['models'][$activity]['time_check_mode'] = [
          '#type' => 'radios',
          '#title' => $this->t('Time check'),
          '#options' => [
            'off' => $this->t('Off: no check'),
            'flag' => $this->t('Flag: ask the caller for an end date; where nobody can be asked, save the fact for review'),
            'reject' => $this->t('Reject: ask the caller for an end date; where nobody can be asked, refuse the fact'),
          ],
          '#description' => $this->t('Asks this decision model, for each fact, whether it is only true for a date or period (ADR-0057). Runs with or without the grounded check, in the same call when both are on.'),
          '#default_value' => $config->get('time_check_mode') ?: 'off',
        ];
        $form['models'][$activity]['time_threshold'] = [
          '#type' => 'number',
          '#title' => $this->t('Time-bound threshold'),
          '#description' => $this->t('A fact counts as time-bound when the score is at or above this value.'),
          '#default_value' => $choice['time_threshold'] ?? NULL,
          '#min' => 0,
          '#max' => 1,
          '#step' => 0.01,
        ];
        $form['models'][$activity]['grounding_mode'] = [
          '#type' => 'radios',
          '#title' => $this->t('Mode'),
          '#options' => [
            'off' => $this->t('Off: no check'),
            'record' => $this->t("Record: store each fact's score, change nothing else"),
            'demote' => $this->t('Demote: also send a fact scoring below the threshold to review (and any fact when the check fails)'),
          ],
          '#description' => $this->t("Runs when the writer sends the original words. It never trusts a fact: starting trust is the writer's permission."),
          '#default_value' => $config->get('grounding_mode') ?: 'off',
        ];
        continue;
      }
      if ($activity !== 'extraction') {
        $form['models'][$activity]['backend'] = [
          '#type' => 'radios',
          '#title' => $this->t('Backend'),
          '#options' => [
            'chat' => $this->t('Chat (structured-output prompt)'),
            'decision' => $this->t('Decision API (typed answers, needs a decision model)'),
          ],
          '#default_value' => $backend,
        ];
      }
      // #states on the provider element itself is dropped by its theme
      // wrapper, so each picker sits in a container that carries it.
      $chat_parent = &$form['models'][$activity];
      if ($activity !== 'extraction') {
        $form['models'][$activity]['chat_box'] = [
          '#type' => 'container',
          '#states' => ['visible' => [$selector => ['value' => 'chat']]],
        ];
        $chat_parent = &$form['models'][$activity]['chat_box'];
      }
      $chat_parent['chat'] = [
        '#type' => 'ai_provider_configuration',
        '#title' => $this->t('Chat model'),
        '#operation_type' => 'chat',
        '#advanced_config' => FALSE,
        '#default_provider_allowed' => TRUE,
        '#default_value' => $backend === 'chat'
          ? $default_value
          : ['provider' => '', 'model' => '', 'use_default' => TRUE],
      ];
      unset($chat_parent);
      if ($activity !== 'extraction') {
        $form['models'][$activity]['decision_box'] = [
          '#type' => 'container',
          '#states' => ['visible' => [$selector => ['value' => 'decision']]],
        ];
        $form['models'][$activity]['decision_box']['decision'] = [
          '#type' => 'ai_provider_configuration',
          '#title' => $this->t('Decision model'),
          '#operation_type' => 'decision',
          '#advanced_config' => FALSE,
          '#default_provider_allowed' => FALSE,
          '#default_value' => $backend === 'decision' ? $default_value : [],
        ];
      }
      if ($activity === 'verifier') {
        $form['models'][$activity]['threshold'] = [
          '#type' => 'number',
          '#title' => $this->t('Verifier threshold'),
          '#description' => $this->t('A decision model confirms a merge only when its probability is above this value. Model-specific: a model that scores faulty merges high needs a higher value, calibrate it with the aim_benchmark eval scripts (hosted Jev separated cleanly at about 0.8 on a small 20-merge set, not a proven value).'),
          '#default_value' => $choice['threshold'] ?? NULL,
          '#min' => 0,
          '#max' => 1,
          '#step' => 0.01,
          '#states' => ['visible' => [$selector => ['value' => 'decision']]],
        ];
      }
    }

    $form['consolidation'] = [
      '#type' => 'details',
      '#group' => 'settings_tabs',
      '#title' => $this->t('Consolidation'),
      '#description' => $this->t("Cosine-distance values from the vector index (0 is identical, larger is less similar). These are specific to the current embeddings model and should be re-checked after any change to the vector server's embeddings engine."),
      '#open' => TRUE,
    ];
    $form['consolidation']['merge_verify'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Verify merged text with a model'),
      '#description' => $this->t('Before an UPDATE merge is accepted, a model confirms every detail of both facts survives. A failing merge is downgraded to ADD (keep both). Checks faithfulness to the inputs, not real-world truth.'),
      '#config_target' => 'aim.settings:merge_verify',
    ];
    $form['consolidation']['compare_distance'] = [
      '#type' => 'number',
      '#title' => $this->t('Comparison distance'),
      '#description' => $this->t('Facts closer than this are compared: identical text is retired as a copy with no model call, any other pair gets one classification call (ADD/UPDATE/NOOP). Farther pairs are left alone at zero cost. There is no automatic merge by distance: a correction ("up to 10 items" for "up to 20") sits as close as a reworded copy.'),
      '#config_target' => 'aim.settings:compare_distance',
      '#min' => 0,
      '#max' => 1,
      '#step' => 0.001,
      '#required' => TRUE,
    ];
    $form['consolidation']['neighbor_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Neighbors compared per fact'),
      '#description' => $this->t("How many of a fact's nearest neighbors consolidation compares it against, nearest first. 1 only ever checks the single closest fact, so a contradiction that is not the closest is missed. Each neighbor inside the ambiguous band can cost one LLM call."),
      '#config_target' => 'aim.settings:neighbor_limit',
      '#min' => 1,
      '#max' => 10,
      '#step' => 1,
      '#required' => TRUE,
    ];

    $form['recall'] = [
      '#type' => 'details',
      '#group' => 'settings_tabs',
      '#title' => $this->t('Recall'),
      '#open' => TRUE,
    ];
    $form['recall']['recall_max_distance'] = [
      '#type' => 'number',
      '#title' => $this->t('Recall maximum distance'),
      '#description' => $this->t('Cosine distance above which a match is dropped from the aim_recall tool (chat and MCP); with nothing left it answers "No relevant facts found". A looser value hands the calling model more near misses to judge; a tighter one drops some answers to broad questions. Question-to-fact distances run larger than the fact-to-fact ones above, and are specific to the current embeddings model: re-check after any change to it.'),
      '#config_target' => 'aim.settings:recall_max_distance',
      '#min' => 0,
      '#max' => 1,
      '#step' => 0.001,
      '#required' => TRUE,
    ];
    $form['recall']['recall_gap'] = [
      '#type' => 'number',
      '#title' => $this->t('Recall gap'),
      '#description' => $this->t("Keep only recalled facts whose distance is within this of the best match's, so a clear winner is not returned with a tail of loosely related facts. 0 turns it off. Applies to the chatbot and MCP recall tools, not to consolidation. Too small drops a legitimate second fact; check it against your real questions."),
      '#config_target' => 'aim.settings:recall_gap',
      '#min' => 0,
      '#max' => 1,
      '#step' => 0.01,
      '#required' => TRUE,
    ];
    $form['recall']['recall_literals'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include exact values in recall'),
      '#description' => $this->t("The aim_recall tool (chat, Site Agent and MCP) also asks the literals finder for an exact value that answers the query, such as a phone number or a web address, and returns it beside the facts, so the calling model never has to choose a separate lookup tool. Costs one decision-model call per recall. Has no effect unless the Literals finder module is enabled. Off, Site Agent and MCP clients get exact values only from [literal:key] tokens in facts or an aim_literal tool added by hand; the chat block's finder-first gate still answers lookups."),
      '#config_target' => 'aim.settings:recall_literals',
    ];

    $form['prompts'] = [
      '#type' => 'details',
      '#group' => 'settings_tabs',
      '#title' => $this->t('Prompts'),
      '#description' => $this->t('The instruction text sent to the chat provider for extraction and consolidation. The requested output shape (the ADD/UPDATE/NOOP decision enum, the scope enum) is enforced by a structured-output JSON schema in code, not by this text - editing the prose below changes how the model reasons, not what fields it must return.'),
      '#open' => FALSE,
    ];
    $form['prompts']['extraction_prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Extraction prompt'),
      '#description' => $this->t('Used by <code>aim:extract</code>. Must contain the placeholder <code>{text}</code>, replaced with the source text being extracted from.'),
      '#config_target' => 'aim.settings:extraction_prompt',
      '#rows' => 14,
      '#required' => TRUE,
    ];
    $form['prompts']['consolidation_prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Consolidation prompt'),
      '#description' => $this->t('Used by <code>aim:consolidate</code> and the automated consolidation queue worker, for pairs that fall in the ambiguous band. Must contain the placeholders <code>{kept_text}</code> (the established fact) and <code>{candidate_text}</code> (the newer fact being evaluated against it).'),
      '#config_target' => 'aim.settings:consolidation_prompt',
      '#rows' => 14,
      '#required' => TRUE,
    ];
    $form['prompts']['merge_prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Merge writer prompt'),
      '#description' => $this->t('Used only when the consolidation classifier is a decision model, which cannot write text: the site default chat model writes the merged fact from this prompt. Must contain <code>{kept_text}</code> and <code>{candidate_text}</code>.'),
      '#config_target' => 'aim.settings:merge_prompt',
      '#rows' => 8,
      '#required' => TRUE,
    ];

    $form['prompts']['merge_verify_prompt'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Merge verification prompt'),
      '#description' => $this->t('Used by the merge verifier when it is a chat model (a decision model is asked typed questions instead and ignores this text). Must contain <code>{kept_text}</code>, <code>{candidate_text}</code> and <code>{merged_text}</code>. Tuned by hand against real merge faults: change it only with a way to re-check.'),
      '#config_target' => 'aim.settings:merge_verify_prompt',
      '#rows' => 14,
      '#required' => TRUE,
    ];

    $form['logging'] = [
      '#type' => 'details',
      '#group' => 'settings_tabs',
      '#title' => $this->t('Logging & Debug'),
      '#description' => $this->t('Warnings and errors (rejected writes, blocked merges, a suspended queue) are always logged to the <em>aim</em> channel, which carries IDs and counts, not fact or query text. Separately, the <em>ai_logging</em> module module records the prompt and reply of each aim model call (extraction, consolidation, merge, verifier, grounded check, chatbot), and that text includes facts and source passages. It is kept per its own limits at /admin/config/ai/logging/settings (ADR-0060).'),
      '#open' => FALSE,
    ];
    $form['logging']['log_audit'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Log audit events'),
      '#description' => $this->t('Writes, consolidation decisions, and trust, untrust, retire and unretire actions, as IDs, scope, user and decision.'),
      '#config_target' => 'aim.settings:log_audit',
    ];
    $form['logging']['log_verbose'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Log verbose detail'),
      '#description' => $this->t('Recall, embedding cache and extraction detail. Noisy on a busy site.'),
      '#config_target' => 'aim.settings:log_verbose',
    ];
    $form['logging']['log_query_text'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Include query and fact text in verbose logs'),
      '#description' => $this->t('Adds the query to each recall entry, and the kept, candidate and merged fact text to each merge verifier entry, for diagnosing a poor match or a rejected merge. Both can contain personal data and will be stored in the log: enable only while investigating, then turn off. Has no effect unless verbose logging is on. Fact text is otherwise never logged.'),
      '#config_target' => 'aim.settings:log_query_text',
      '#states' => ['disabled' => [':input[name="log_verbose"]' => ['checked' => FALSE]]],
    ];

    $form['logging']['debug'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Debugging'),
      '#description' => $this->t('Switches that trade safety for visibility while building or demonstrating. Leave all off in production.'),
    ];
    $form['logging']['debug']['show_redacted_facts'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Show redacted facts (debug)'),
      '#description' => $this->t('A fact that names a literal the viewer cannot read is normally withheld from recall() whole. When on, it is returned with <code>[redacted]</code> in place of the value, so you can see what is being hidden and why. Leave off in production: the gap reveals that a restricted value exists.'),
      '#config_target' => 'aim.settings:show_redacted_facts',
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // The immutable copy: validation has already put the submitted values on
    // the editable one, which the factory shares.
    $before = $this->configFactory()->get('aim.settings')->getRawData();
    $activities = [];
    foreach (['extraction', 'consolidation', 'verifier', 'grounding'] as $activity) {
      $value = $form_state->getValue(['models', $activity]) ?? [];
      $backend = $activity === 'grounding' || ($activity !== 'extraction' && ($value['backend'] ?? 'chat') === 'decision') ? 'decision' : 'chat';
      $picked = $value[$backend . '_box'][$backend] ?? $value[$backend] ?? [];
      $use_default = $backend === 'chat' && !empty($picked['use_default']);
      $activities[$activity] = [
        'backend' => $backend,
        'provider' => $use_default ? '' : (string) ($picked['provider'] ?? ''),
        'model' => $use_default ? '' : (string) ($picked['model'] ?? ''),
      ];
      // A blank field (the verifier's is hidden with a chat backend) keeps
      // the stored value; there is no default in code to fall back to.
      $keys = match ($activity) {
        'verifier' => ['threshold'],
        'grounding' => ['threshold', 'time_threshold', 'max_questions'],
        default => [],
      };
      foreach ($keys as $key) {
        $submitted = $value[$key] ?? '';
        $stored = $this->config('aim.settings')->get("activities.$activity.$key");
        if ($submitted !== '' && $submitted !== NULL) {
          $activities[$activity][$key] = $key === 'max_questions' ? (int) $submitted : (float) $submitted;
        }
        elseif ($stored !== NULL) {
          $activities[$activity][$key] = $stored;
        }
      }
    }

    $this->configFactory()->getEditable('aim.settings')
      ->set('activities', $activities)
      ->set('grounding_mode', $form_state->getValue(['models', 'grounding', 'grounding_mode']) ?: 'off')
      ->set('time_check_mode', $form_state->getValue(['models', 'grounding', 'time_check_mode']) ?: 'off')
      ->save();
    parent::submitForm($form, $form_state);

    // A threshold changed here was chosen for the model now in use. One left
    // alone keeps its record, so aim:status can say the model has moved on.
    $config = $this->configFactory()->getEditable('aim.settings');
    $changed = FALSE;
    foreach ($this->settings->thresholdModels() as $name => $model) {
      $key = AimSettings::TUNED_THRESHOLDS[$name];
      if ((float) $config->get($key) !== (float) NestedArray::getValue($before, explode('.', $key))) {
        $config->set('tuned_for.' . $name, $model);
        $changed = TRUE;
      }
    }
    if ($changed) {
      $config->save();
    }
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    // Query text logging rides on the verbose tier; enforce that here
    // rather than trusting #states, which is client-side only.
    if (!$form_state->getValue('log_verbose')) {
      $form_state->setValue('log_query_text', FALSE);
    }

    parent::validateForm($form, $form_state);

    if (!str_contains((string) $form_state->getValue('extraction_prompt'), '{text}')) {
      $form_state->setErrorByName('extraction_prompt', $this->t('The extraction prompt must contain the placeholder %placeholder.', ['%placeholder' => '{text}']));
    }

    $consolidation_prompt = (string) $form_state->getValue('consolidation_prompt');
    foreach (['{kept_text}', '{candidate_text}'] as $placeholder) {
      if (!str_contains($consolidation_prompt, $placeholder)) {
        $form_state->setErrorByName('consolidation_prompt', $this->t('The consolidation prompt must contain the placeholder %placeholder.', ['%placeholder' => $placeholder]));
      }
      if (!str_contains((string) $form_state->getValue('merge_prompt'), $placeholder)) {
        $form_state->setErrorByName('merge_prompt', $this->t('The merge writer prompt must contain the placeholder %placeholder.', ['%placeholder' => $placeholder]));
      }
    }

    $verify_prompt = (string) $form_state->getValue('merge_verify_prompt');
    foreach (['{kept_text}', '{candidate_text}', '{merged_text}'] as $placeholder) {
      if (!str_contains($verify_prompt, $placeholder)) {
        $form_state->setErrorByName('merge_verify_prompt', $this->t('The merge verification prompt must contain the placeholder %placeholder.', ['%placeholder' => $placeholder]));
      }
    }

    // A grounded check in shadow or enforce mode with no model chosen would
    // quietly do nothing.
    $grounding_mode = $form_state->getValue(['models', 'grounding', 'grounding_mode']) ?: 'off';
    $grounding_model = $form_state->getValue(['models', 'grounding', 'decision']) ?? [];
    if ($grounding_mode !== 'off' && (empty($grounding_model['provider']) || empty($grounding_model['model']))) {
      $form_state->setErrorByName('models][grounding][decision', $this->t('The grounded check is set to %mode but has no decision model. Choose one, or set the mode to Off.', ['%mode' => $grounding_mode]));
    }

    $time_mode = $form_state->getValue(['models', 'grounding', 'time_check_mode']) ?: 'off';
    if ($time_mode !== 'off' && (empty($grounding_model['provider']) || empty($grounding_model['model']))) {
      $form_state->setErrorByName('models][grounding][decision', $this->t('The time check is set to %mode but has no decision model. Choose one in the grounded check, or set the time check to Off.', ['%mode' => $time_mode]));
    }

    // A decision classifier hands UPDATE merges to the default chat model.
    if (($form_state->getValue(['models', 'consolidation', 'backend']) ?? 'chat') === 'decision'
      && empty($this->settings->getDefaultChatProvider())) {
      $form_state->setErrorByName('models][consolidation][backend', $this->t('A decision classifier needs a site default chat provider (to write merged facts). Set one at /admin/config/ai/settings.'));
    }
  }

}
