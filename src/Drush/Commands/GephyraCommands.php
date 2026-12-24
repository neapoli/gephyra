<?php

namespace Drupal\gephyra\Drush\Commands;

use Drupal\gephyra\ControlloServizio;
use Drupal\gephyra\Exception\GephyraException;
use Drupal\gephyra\GephyraClient;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Comandi Drush del modulo Gephýra.
 */
class GephyraCommands extends DrushCommands {

  /**
   * Costruttore.
   *
   * @param \Drupal\gephyra\GephyraClient $client
   *   Il client delle API.
   * @param \Drupal\gephyra\ControlloServizio $controllo
   *   Il controllo dei servizi.
   */
  public function __construct(protected GephyraClient $client, protected ControlloServizio $controllo) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    return new static($container->get('gephyra.client'), $container->get('gephyra.controllo'));
  }

  /**
   * Prova il collegamento: chiede un token nuovo e fa la chiamata di prova.
   */
  #[CLI\Command(name: 'gephyra:prova', aliases: ['gephyra-prova'])]
  #[CLI\Argument(name: 'fornitore', description: 'Id del fornitore (ad esempio argo). Se manca, quello scelto nelle impostazioni.')]
  #[CLI\Usage(name: 'drush gephyra:prova', description: 'Prova il fornitore scelto nelle impostazioni.')]
  #[CLI\Usage(name: 'drush gephyra:prova argo', description: 'Prova Argo.')]
  public function prova(?string $fornitore = NULL): int {
    try {
      $esito = $this->client->prova($fornitore);
    }
    catch (GephyraException $e) {
      $this->logger()->error('Collegamento non riuscito. ' . $e->getMessage());
      return self::EXIT_FAILURE;
    }
    $this->logger()->success('Collegamento riuscito. ' . $esito);
    return self::EXIT_SUCCESS;
  }

  /**
   * Controlla un servizio: se risponde e quali campi restituisce.
   *
   * Solo campi e conteggi, mai valori personali (salvo i campi a codice come
   * la mansione). Senza servizio elenca quelli del fornitore.
   */
  #[CLI\Command(name: 'gephyra:controlla', aliases: ['gephyra-controlla'])]
  #[CLI\Argument(name: 'fornitore', description: 'Id del fornitore, ad esempio argo.')]
  #[CLI\Argument(name: 'servizio', description: 'Percorso del servizio, ad esempio personale/anagrafiche. Se manca, elenca i servizi.')]
  #[CLI\Option(name: 'anno', description: 'Anno di inizio dell\'anno scolastico (predefinito: quello in corso).')]
  #[CLI\Option(name: 'dominio', description: 'Protocollo e dominio del sito, per i servizi degli articoli.')]
  #[CLI\Option(name: 'tipo-dato', description: 'C (creditori) o D (debitori), per il bilancio.')]
  #[CLI\Option(name: 'giorno', description: 'Giorno AAAA-MM-GG, per le domande MAD.')]
  #[CLI\Usage(name: 'drush gephyra:controlla argo', description: 'Elenca i servizi di Argo.')]
  #[CLI\Usage(name: 'drush gephyra:controlla argo argoweb/utenti --dominio=https://www.scuola.edu.it', description: 'Controlla gli articoli di Argo Web.')]
  #[CLI\Usage(name: 'drush gephyra:controlla argo personale/anagrafiche --anno=2026', description: 'Controlla il personale.')]
  public function controlla(
    string $fornitore,
    ?string $servizio = NULL,
    array $options = [
      'anno' => self::OPT,
      'dominio' => self::OPT,
      'tipo-dato' => self::OPT,
      'giorno' => self::OPT,
    ],
  ): int {
    try {
      $servizi = $this->client->fornitore($fornitore)->servizi();
      if ($servizio === NULL) {
        $righe = [];
        foreach ($servizi as $percorso => $s) {
          $righe[] = [$percorso, $s['metodo'], $s['parametro'] ?? '-', $s['gruppo'] . ' – ' . $s['descrizione']];
        }
        $this->io()->table(['Servizio', 'Metodo', 'Parametro', 'Descrizione'], $righe);
        return self::EXIT_SUCCESS;
      }
      $parametri = array_filter([
        'anno' => $options['anno'],
        'dominio' => $options['dominio'],
        'tipo_dato' => $options['tipo-dato'],
        'giorno' => $options['giorno'],
      ], fn($v) => $v !== NULL && $v !== '');
      $esito = $this->controllo->controlla($fornitore, $servizio, $parametri);
    }
    catch (GephyraException $e) {
      $this->logger()->error($e->getMessage());
      return self::EXIT_FAILURE;
    }

    $righe = [
      ['Servizio', $esito['metodo'] . ' ' . $esito['servizio']],
      ['Parametri', $esito['dati'] ? json_encode($esito['dati'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '-'],
      ['Attivo', $esito['attivo'] ? 'sì' : 'no'],
      ['Codice HTTP', $esito['codice'] ?: '-'],
      ['Tempo', $esito['durata'] . ' ms'],
    ];
    if ($esito['errore']) {
      $righe[] = ['Errore', $esito['errore']];
      foreach ($esito['dettagli'] as $chiave => $valore) {
        $righe[] = ['Errore: ' . $chiave, $valore];
      }
    }
    else {
      $righe[] = ['Forma', $esito['forma']];
      foreach ($esito['busta'] as $chiave => $valore) {
        $righe[] = ['Busta: ' . $chiave, $valore];
      }
      $righe[] = ['Record', $esito['totale']];
    }
    $this->io()->table(['Esito', ''], $righe);

    if ($esito['campi']) {
      $righe = [];
      foreach ($esito['campi'] as $nome => $campo) {
        $valori = [];
        foreach ($campo['valori'] ?? [] as $valore => $conteggio) {
          $valori[] = $valore . ': ' . $conteggio;
        }
        $righe[] = [
          $nome,
          implode(', ', array_keys($campo['tipi'])) ?: '-',
          $campo['compilati'],
          $campo['vuoti'],
          $campo['assenti'] ?? '-',
          implode('; ', $valori),
        ];
      }
      $this->io()->table(['Campo', 'Tipo', 'Compilati', 'Vuoti', 'Assenti', 'Valori (campi a codice)'], $righe);
    }
    return $esito['attivo'] ? self::EXIT_SUCCESS : self::EXIT_FAILURE;
  }

}
