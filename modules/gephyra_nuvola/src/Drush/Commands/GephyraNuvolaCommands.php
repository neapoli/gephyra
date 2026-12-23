<?php

namespace Drupal\gephyra_nuvola\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\gephyra\Exception\GephyraException;
use Drupal\gephyra_nuvola\FeedCircolari;
use Drupal\gephyra_nuvola\ImportaCircolari;
use Drupal\gephyra_nuvola\ImportaFinanziamenti;
use Drupal\gephyra_nuvola\ImportaSindacale;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Comandi Drush di Gephýra - Nuvola.
 */
class GephyraNuvolaCommands extends DrushCommands {

  /**
   * Costruttore.
   *
   * @param \Drupal\gephyra_nuvola\FeedCircolari $feedCircolari
   *   Il feed delle circolari.
   * @param \Drupal\gephyra_nuvola\ImportaCircolari $importaCircolari
   *   L'importazione delle circolari.
   * @param \Drupal\gephyra_nuvola\ImportaFinanziamenti $importaFinanziamenti
   *   L'importazione dei finanziamenti.
   * @param \Drupal\gephyra_nuvola\ImportaSindacale $importaSindacale
   *   L'importazione della bacheca sindacale.
   */
  public function __construct(
    protected FeedCircolari $feedCircolari,
    protected ImportaCircolari $importaCircolari,
    protected ImportaFinanziamenti $importaFinanziamenti,
    protected ImportaSindacale $importaSindacale,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new static(
      $container->get('gephyra_nuvola.feed_circolari'),
      $container->get('gephyra_nuvola.importa_circolari'),
      $container->get('gephyra_nuvola.importa_finanziamenti'),
      $container->get('gephyra_nuvola.importa_sindacale'),
    );
  }

  /**
   * Elenca le voci del feed delle circolari di Nuvola, senza importarle.
   */
  #[CLI\Command(name: 'gephyra-nuvola:feed', aliases: ['gephyra-nuvola-feed'])]
  #[CLI\Option(name: 'tutte', description: 'Mostra anche le voci con un titolario diverso da quelli delle circolari.')]
  #[CLI\FieldLabels(labels: [
    'guid' => 'Id',
    'data' => 'Data',
    'titolario' => 'Titolario',
    'circolare' => 'Circolare',
    'titolo' => 'Titolo',
    'link' => 'Link',
  ])]
  #[CLI\DefaultTableFields(fields: ['guid', 'data', 'titolario', 'circolare', 'titolo'])]
  #[CLI\Usage(name: 'drush gephyra-nuvola:feed', description: 'Le circolari del feed.')]
  #[CLI\Usage(name: 'drush gephyra-nuvola:feed --tutte', description: 'Tutte le voci del feed, anche avvisi e bandi.')]
  public function feed(array $options = ['tutte' => FALSE, 'format' => 'table']): RowsOfFields|int {
    try {
      $voci = $this->feedCircolari->voci();
    }
    catch (GephyraException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    $righe = [];
    foreach ($voci as $voce) {
      if (!$options['tutte'] && !$voce['circolare']) {
        continue;
      }
      $righe[] = [
        'guid' => $voce['guid'],
        'data' => $voce['data']?->format('d/m/Y H:i') ?? '',
        'titolario' => $voce['titolario'],
        'circolare' => $voce['circolare'] ? 'sì' : 'no',
        'titolo' => $voce['titolo'],
        'link' => $voce['link'],
      ];
    }
    $this->logger()->notice(sprintf('%d voci nel feed, %d mostrate.', count($voci), count($righe)));
    return new RowsOfFields($righe);
  }

  /**
   * Importa circolari e notizie nuove del feed di Nuvola, come fa il cron.
   *
   * Senza --solo tratta i tipi attivi nelle impostazioni; con --solo quel
   * tipo, anche se è spento (utile con --prova prima di attivarlo).
   */
  #[CLI\Command(name: 'gephyra-nuvola:importa', aliases: ['gephyra-nuvola-importa'])]
  #[CLI\Option(name: 'prova', description: 'Mostra cosa verrebbe importato, senza scaricare allegati né salvare.')]
  #[CLI\Option(name: 'solo', description: 'Solo un tipo: circolari o notizie, anche se spento nelle impostazioni.')]
  #[CLI\FieldLabels(labels: [
    'guid' => 'Id',
    'tipo' => 'Tipo',
    'data' => 'Data',
    'numero' => 'Numero',
    'titolo' => 'Titolo',
    'allegati' => 'Allegati',
    'scadenza' => 'Spubblica il',
    'esito' => 'Esito',
    'nid' => 'Nodo',
  ])]
  #[CLI\DefaultTableFields(fields: ['guid', 'tipo', 'data', 'numero', 'titolo', 'allegati', 'scadenza', 'esito', 'nid'])]
  #[CLI\Usage(name: 'drush gephyra-nuvola:importa --prova', description: 'Cosa verrebbe importato.')]
  #[CLI\Usage(name: 'drush gephyra-nuvola:importa', description: 'Importa circolari e notizie nuove, secondo le impostazioni.')]
  #[CLI\Usage(name: 'drush gephyra-nuvola:importa --prova --solo=notizie', description: 'Quali notizie verrebbero importate, anche con le notizie spente.')]
  public function importa(array $options = ['prova' => FALSE, 'solo' => self::REQ, 'format' => 'table']): RowsOfFields|int {
    $tipi = match ($options['solo']) {
      NULL => NULL,
      'circolari' => ['circolare'],
      'notizie' => ['notizia'],
      default => FALSE,
    };
    if ($tipi === FALSE) {
      $this->logger()->error('--solo vuole «circolari» o «notizie».');
      return self::EXIT_FAILURE;
    }
    try {
      $esiti = $this->importaCircolari->importa((bool) $options['prova'], $tipi);
    }
    catch (GephyraException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    if (!$esiti) {
      $this->logger()->notice('Niente da importare: nessuna voce dalla data di partenza in poi, oppure importazioni spente nelle impostazioni.');
    }
    return new RowsOfFields($esiti);
  }

  /**
   * Aggiunge a circolari e notizie già importate gli allegati mancanti.
   *
   * Rilegge la pagina di Nuvola di ogni contenuto creato dall'importazione e
   * aggiunge i file che non ci sono, senza toccare il resto.
   */
  #[CLI\Command(name: 'gephyra-nuvola:completa-allegati', aliases: ['gephyra-nuvola-completa-allegati'])]
  #[CLI\Option(name: 'prova', description: 'Mostra cosa verrebbe aggiunto, senza scaricare né salvare.')]
  #[CLI\FieldLabels(labels: [
    'guid' => 'Id',
    'tipo' => 'Tipo',
    'nid' => 'Nodo',
    'titolo' => 'Titolo',
    'sul_sito' => 'Sul sito',
    'su_nuvola' => 'Su Nuvola',
    'mancanti' => 'Mancanti',
    'esito' => 'Esito',
  ])]
  #[CLI\DefaultTableFields(fields: ['guid', 'tipo', 'nid', 'titolo', 'sul_sito', 'su_nuvola', 'mancanti', 'esito'])]
  #[CLI\Usage(name: 'drush gephyra-nuvola:completa-allegati --prova', description: 'Quali allegati mancano.')]
  #[CLI\Usage(name: 'drush gephyra-nuvola:completa-allegati', description: 'Scarica e aggiunge gli allegati mancanti.')]
  public function completaAllegati(array $options = ['prova' => FALSE, 'format' => 'table']): RowsOfFields|int {
    try {
      $righe = $this->importaCircolari->completaAllegati((bool) $options['prova']);
    }
    catch (GephyraException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    if (!$righe) {
      $this->logger()->notice('Nessun contenuto importato da Nuvola su questo sito.');
    }
    return new RowsOfFields($righe);
  }

  /**
   * Importa i finanziamenti dalle loro bacheche di Nuvola, senza limite.
   *
   * Legge le bacheche indicate nelle impostazioni (o in --bacheche), anche con
   * l'importazione spenta: così si prova prima di attivarla.
   */
  #[CLI\Command(name: 'gephyra-nuvola:finanziamenti', aliases: ['gephyra-nuvola-finanziamenti'])]
  #[CLI\Option(name: 'prova', description: 'Mostra i dati trovati nei PDF e cosa si farebbe, senza salvare.')]
  #[CLI\Option(name: 'bacheche', description: 'Solo queste bacheche, ad esempio 7,9 o 15-22.')]
  #[CLI\Option(name: 'limite', description: 'Quanti documenti importare al massimo.')]
  #[CLI\FieldLabels(labels: [
    'bacheca' => 'Bacheca',
    'titolo' => 'Titolo',
    'nid' => 'Nodo',
    'cup' => 'CUP',
    'codice' => 'Codice',
    'importo' => 'Importo',
    'inizio' => 'Inizio',
    'tipologia' => 'Tipologia',
    'documenti' => 'Nuovi/tutti',
    'esito' => 'Esito',
  ])]
  #[CLI\DefaultTableFields(fields: ['bacheca', 'titolo', 'nid', 'cup', 'importo', 'inizio', 'tipologia', 'documenti', 'esito'])]
  #[CLI\Usage(name: 'drush gephyra-nuvola:finanziamenti --prova', description: 'I dati trovati per ogni bacheca, senza salvare.')]
  #[CLI\Usage(name: 'drush gephyra-nuvola:finanziamenti --bacheche=7', description: 'Importa solo la bacheca 7.')]
  public function finanziamenti(array $options = ['prova' => FALSE, 'bacheche' => self::REQ, 'limite' => self::REQ, 'format' => 'table']): RowsOfFields|int {
    $bacheche = NULL;
    if ($options['bacheche'] !== NULL) {
      $bacheche = ImportaFinanziamenti::numeriBacheche((string) $options['bacheche']);
      if (!$bacheche) {
        $this->logger()->error('--bacheche vuole numeri separati da virgole o intervalli come 15-22.');
        return self::EXIT_FAILURE;
      }
    }
    try {
      $righe = $this->importaFinanziamenti->importaFinanziamenti((bool) $options['prova'], $options['limite'] !== NULL ? max(1, (int) $options['limite']) : NULL, $bacheche);
    }
    catch (GephyraException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    if (!$righe) {
      $this->logger()->notice('Nessuna bacheca dei finanziamenti indicata nelle impostazioni.');
    }
    return new RowsOfFields($righe);
  }

  /**
   * Importa come notizie i documenti nuovi della bacheca sindacale.
   *
   * Funziona anche con l'importazione spenta: così si prova prima di
   * attivarla.
   */
  #[CLI\Command(name: 'gephyra-nuvola:sindacale', aliases: ['gephyra-nuvola-sindacale'])]
  #[CLI\Option(name: 'prova', description: 'Mostra cosa verrebbe importato, senza scaricare allegati né salvare.')]
  #[CLI\FieldLabels(labels: [
    'guid' => 'Id',
    'data' => 'Data',
    'sezione' => 'Sottosezione',
    'titolo' => 'Titolo',
    'allegati' => 'Allegati',
    'scadenza' => 'Spubblica il',
    'esito' => 'Esito',
    'nid' => 'Nodo',
  ])]
  #[CLI\DefaultTableFields(fields: ['guid', 'data', 'sezione', 'titolo', 'allegati', 'scadenza', 'esito', 'nid'])]
  #[CLI\Usage(name: 'drush gephyra-nuvola:sindacale --prova', description: 'Cosa verrebbe importato.')]
  #[CLI\Usage(name: 'drush gephyra-nuvola:sindacale', description: 'Importa i documenti nuovi della bacheca sindacale.')]
  public function sindacale(array $options = ['prova' => FALSE, 'format' => 'table']): RowsOfFields|int {
    try {
      $righe = $this->importaSindacale->importaSindacale((bool) $options['prova']);
    }
    catch (GephyraException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    if (!$righe) {
      $this->logger()->notice('Nessun documento della bacheca sindacale dalla data di partenza in poi.');
    }
    return new RowsOfFields($righe);
  }

}
