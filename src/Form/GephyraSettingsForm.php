<?php

namespace Drupal\gephyra\Form;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\gephyra\ControlloServizio;
use Drupal\gephyra\Exception\GephyraException;
use Drupal\gephyra\GephyraClient;
use Drupal\gephyra\GephyraFornitoreManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Impostazioni di Gephýra: fornitore, attesa, prova del collegamento.
 *
 * Contiene anche lo strumento «Controlla un servizio»: un servizio per volta,
 * per vedere se risponde e quali campi restituisce, senza valori personali.
 *
 * Le credenziali non si inseriscono qui: stanno in settings.php, e la pagina
 * dice solo se ci sono.
 */
class GephyraSettingsForm extends ConfigFormBase {

  /**
   * Costruttore.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   La configurazione.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   La configurazione tipizzata.
   * @param \Drupal\gephyra\GephyraFornitoreManager $fornitoreManager
   *   I fornitori disponibili.
   * @param \Drupal\gephyra\GephyraClient $client
   *   Il client delle API.
   * @param \Drupal\gephyra\ControlloServizio $controllo
   *   Il controllo dei servizi.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typed_config_manager,
    protected GephyraFornitoreManager $fornitoreManager,
    protected GephyraClient $client,
    protected ControlloServizio $controllo,
  ) {
    parent::__construct($config_factory, $typed_config_manager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('plugin.manager.gephyra_fornitore'),
      $container->get('gephyra.client'),
      $container->get('gephyra.controllo'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'gephyra_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['gephyra.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('gephyra.settings');

    $opzioni = [];
    foreach ($this->fornitoreManager->getDefinitions() as $id => $definizione) {
      $opzioni[$id] = $definizione['label'];
    }
    asort($opzioni);

    if (!$opzioni) {
      $this->messenger()->addWarning($this->t('Nessun fornitore disponibile: attivare il sottomodulo del gestionale usato dalla scuola (ad esempio Gephýra - Argo).'));
    }

    $form['fornitore'] = [
      '#type' => 'select',
      '#title' => $this->t('Fornitore'),
      '#description' => $this->t('Il gestionale della segreteria a cui collegarsi. Compaiono solo i fornitori il cui sottomodulo è attivo.'),
      '#options' => $opzioni,
      '#empty_option' => $this->t('- Nessuno -'),
      '#default_value' => $config->get('fornitore') ?: '',
    ];

    $form['credenziali'] = [
      '#type' => 'details',
      '#title' => $this->t('Credenziali'),
      '#open' => TRUE,
    ];
    $righe = [];
    foreach ($opzioni as $id => $etichetta) {
      $fornitore = $this->fornitoreManager->createInstance($id);
      if ($this->client->haCredenziali($id)) {
        $stato = $this->t('presenti');
      }
      else {
        $stato = $fornitore->credenzialiObbligatorie() ? $this->t('mancanti') : $this->t('mancanti (facoltative: servono solo per le API)');
      }
      $righe[] = [
        $etichetta,
        $fornitore->tipoCredenziali() === 'token' ? $this->t('token') : $this->t('client ID e secret'),
        $stato,
      ];
    }
    $form['credenziali']['stato'] = [
      '#type' => 'table',
      '#header' => [$this->t('Fornitore'), $this->t('Tipo'), $this->t('Credenziali in settings.php')],
      '#rows' => $righe,
      '#empty' => $this->t('Nessun fornitore disponibile.'),
    ];
    $form['credenziali']['spiegazione'] = [
      '#type' => 'item',
      '#markup' => $this->t('Le credenziali (client ID e secret, oppure un token) sono rilasciate dal fornitore alla scuola e danno accesso ai dati personali di alunni e personale: non si inseriscono da questa pagina ma nel file <em>settings.php</em> del sito, che non va mai in Git:') .
      '<pre>$settings[\'gephyra\'][\'argo\'] = [
  \'client_id\' =&gt; \'…\',
  \'client_secret\' =&gt; \'…\',
];
$settings[\'gephyra\'][\'nuvola\'] = [
  \'token\' =&gt; \'…\',
];</pre>',
    ];

    $form['timeout'] = [
      '#type' => 'number',
      '#title' => $this->t('Tempo massimo di attesa'),
      '#description' => $this->t('Secondi dopo i quali una chiamata al fornitore viene abbandonata.'),
      '#field_suffix' => $this->t('secondi'),
      '#min' => 5,
      '#max' => 300,
      '#default_value' => $config->get('timeout') ?: 30,
    ];

    $form = parent::buildForm($form, $form_state);

    $form['actions']['prova'] = [
      '#type' => 'submit',
      '#value' => $this->t('Prova collegamento'),
      '#submit' => ['::prova'],
      '#weight' => 10,
    ];

    $this->controlloForm($form, $form_state, $opzioni);

    return $form;
  }

  /**
   * La sezione «Controlla un servizio», dopo i pulsanti delle impostazioni.
   *
   * @param array $form
   *   Il modulo.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   Lo stato del modulo.
   * @param array $fornitori
   *   Nome dei fornitori attivi, per id.
   */
  protected function controlloForm(array &$form, FormStateInterface $form_state, array $fornitori): void {
    $servizi = [];
    $per_parametro = [];
    foreach ($fornitori as $id => $etichetta) {
      foreach ($this->fornitoreManager->createInstance($id)->servizi() as $percorso => $servizio) {
        $chiave = $id . '|' . $percorso;
        $servizi[(string) $etichetta][$chiave] = $servizio['gruppo'] . ' – ' . $servizio['descrizione'] . ' (' . $servizio['metodo'] . ' ' . $percorso . ')';
        if ($servizio['parametro']) {
          $per_parametro[$servizio['parametro']][] = $chiave;
        }
      }
    }
    if (!$servizi) {
      return;
    }

    $form['controllo'] = [
      '#type' => 'details',
      '#title' => $this->t('Controlla un servizio'),
      '#open' => TRUE,
      '#tree' => TRUE,
      '#weight' => 100,
      '#description' => $this->t('Un servizio per volta: mostra se risponde e, per ogni campo restituito, quanti record lo hanno compilato e quanti vuoto. Non mostra nomi, codici fiscali o altri valori personali (solo i valori dei campi a codice, come la mansione), non salva la risposta e nel registro annota solo servizio e codice HTTP.'),
    ];
    $form['controllo']['servizio'] = [
      '#type' => 'select',
      '#title' => $this->t('Servizio'),
      '#options' => $servizi,
      '#default_value' => $form_state->getValue(['controllo', 'servizio']),
      '#description' => $this->t('Nell\'ordine della documentazione del fornitore.'),
    ];

    $campi = [
      'anno' => [
        '#type' => 'number',
        '#title' => $this->t('Anno'),
        '#min' => 2000,
        '#max' => 2100,
        '#default_value' => ControlloServizio::annoScolastico(),
        '#description' => $this->t('Anno di inizio dell\'anno scolastico.'),
      ],
      'dominio' => [
        '#type' => 'textfield',
        '#title' => $this->t('Dominio'),
        '#default_value' => $this->getRequest()->getSchemeAndHttpHost(),
        '#description' => $this->t('Protocollo e dominio del sito, ad esempio https://www.scuola.edu.it.'),
      ],
      'tipo_dato' => [
        '#type' => 'select',
        '#title' => $this->t('Tipo di dato'),
        '#options' => ['C' => $this->t('Creditori'), 'D' => $this->t('Debitori')],
        '#default_value' => 'C',
      ],
      'giorno' => [
        '#type' => 'date',
        '#title' => $this->t('Giorno'),
        '#default_value' => date('Y-m-d'),
      ],
    ];
    foreach ($campi as $nome => $campo) {
      if (empty($per_parametro[$nome])) {
        continue;
      }
      $condizioni = [];
      foreach ($per_parametro[$nome] as $chiave) {
        if ($condizioni) {
          $condizioni[] = 'or';
        }
        $condizioni[] = [':input[name="controllo[servizio]"]' => ['value' => $chiave]];
      }
      $form['controllo'][$nome] = $campo + ['#states' => ['visible' => $condizioni]];
    }

    $form['controllo']['controlla'] = [
      '#type' => 'submit',
      '#value' => $this->t('Controlla'),
      '#submit' => ['::controlla'],
      '#limit_validation_errors' => [['controllo']],
    ];

    if ($esito = $form_state->get('gephyra_controllo')) {
      $form['controllo']['esito'] = $this->esito($esito);
    }
  }

  /**
   * Il risultato del controllo, da mostrare sotto il pulsante.
   */
  protected function esito(array $esito): array {
    $dati = $esito['dati'] ? json_encode($esito['dati'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '-';
    $riepilogo = [
      [$this->t('Servizio'), $esito['metodo'] . ' ' . $esito['servizio']],
      [$this->t('Parametri'), $dati],
      [$this->t('Attivo'), $esito['attivo'] ? $this->t('sì') : $this->t('no')],
      [$this->t('Codice HTTP'), $esito['codice'] ?: '-'],
      [$this->t('Tempo'), $this->t('@ms ms', ['@ms' => $esito['durata']])],
    ];
    if ($esito['errore']) {
      $riepilogo[] = [$this->t('Errore'), $esito['errore']];
      foreach ($esito['dettagli'] as $chiave => $valore) {
        $riepilogo[] = [$this->t('Errore: @voce', ['@voce' => $chiave]), $valore];
      }
    }
    else {
      $forme = [
        'busta' => $this->t('busta con success/data'),
        'lista' => $this->t('lista semplice'),
        'oggetto' => $this->t('un solo oggetto'),
        'testo' => $this->t('testo, non JSON'),
        'vuota' => $this->t('vuota'),
      ];
      $riepilogo[] = [$this->t('Forma della risposta'), $forme[$esito['forma']] ?? $esito['forma']];
      foreach ($esito['busta'] as $chiave => $valore) {
        $riepilogo[] = [$this->t('Busta: @voce', ['@voce' => $chiave]), $valore];
      }
      $riepilogo[] = [$this->t('Record'), $esito['totale']];
    }

    $elemento = [
      '#type' => 'container',
      'riepilogo' => [
        '#type' => 'table',
        '#caption' => $this->t('Esito'),
        '#rows' => $riepilogo,
      ],
    ];
    if ($esito['campi']) {
      $righe = [];
      foreach ($esito['campi'] as $nome => $campo) {
        $valori = '';
        if ($campo['valori'] !== NULL) {
          $pezzi = [];
          foreach ($campo['valori'] as $valore => $conteggio) {
            $pezzi[] = $valore . ': ' . $conteggio;
          }
          $valori = implode('; ', $pezzi);
        }
        $righe[] = [
          $nome,
          implode(', ', array_keys($campo['tipi'])) ?: '-',
          $campo['compilati'],
          $campo['vuoti'],
          $campo['assenti'] ?? '-',
          $valori,
        ];
      }
      $elemento['campi'] = [
        '#type' => 'table',
        '#caption' => $this->t('Campi'),
        '#header' => [
          $this->t('Campo'),
          $this->t('Tipo'),
          $this->t('Compilati'),
          $this->t('Vuoti'),
          $this->t('Assenti'),
          $this->t('Valori (solo campi a codice)'),
        ],
        '#rows' => $righe,
      ];
      $elemento['nota'] = [
        '#type' => 'item',
        '#markup' => $this->t('«Vuoti»: null o testo vuoto. «Assenti»: record senza quel campo. I campi con «[].» sono dentro una lista: si contano gli elementi della lista, non i record.'),
      ];
    }
    return $elemento;
  }

  /**
   * Controlla il servizio scelto e mostra il risultato nella pagina.
   */
  public function controlla(array &$form, FormStateInterface $form_state) {
    $valori = (array) $form_state->getValue('controllo');
    [$fornitore, $servizio] = explode('|', (string) ($valori['servizio'] ?? ''), 2) + [1 => ''];
    try {
      $form_state->set('gephyra_controllo', $this->controllo->controlla($fornitore, $servizio, $valori));
    }
    catch (GephyraException $e) {
      $form_state->set('gephyra_controllo', NULL);
      $this->messenger()->addError($e->getMessage());
    }
    $form_state->setRebuild();
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config('gephyra.settings')
      ->set('fornitore', (string) $form_state->getValue('fornitore'))
      ->set('timeout', (int) $form_state->getValue('timeout'))
      ->save();
    parent::submitForm($form, $form_state);
  }

  /**
   * Prova il collegamento con il fornitore scelto nel modulo.
   *
   * Non salva: prova quello che è selezionato in quel momento.
   */
  public function prova(array &$form, FormStateInterface $form_state) {
    $id = (string) $form_state->getValue('fornitore');
    if ($id === '') {
      $this->messenger()->addError($this->t('Scegliere prima un fornitore.'));
      return;
    }
    try {
      $esito = $this->client->prova($id);
      $this->messenger()->addStatus($this->t('Collegamento riuscito. @esito', ['@esito' => $esito]));
    }
    catch (GephyraException $e) {
      $this->messenger()->addError($this->t('Collegamento non riuscito. @errore', ['@errore' => $e->getMessage()]));
    }
    $form_state->setRebuild();
  }

}
