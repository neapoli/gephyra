<?php

namespace Drupal\gephyra;

use Drupal\gephyra\Exception\GephyraException;
use GuzzleHttp\Exception\RequestException;

/**
 * Controlla un servizio del fornitore: se risponde e cosa restituisce.
 *
 * Il risultato contiene solo la forma della risposta, il numero di record e,
 * per ogni campo, quanti record lo hanno compilato, vuoto o assente. Valori
 * veri solo per i campi a codice dichiarati dal fornitore (ad esempio la
 * mansione), con il conteggio. La risposta non viene salvata né registrata.
 */
class ControlloServizio {

  /**
   * Profondità massima dei campi annidati analizzati.
   */
  const PROFONDITA = 3;

  /**
   * Lunghezza massima dei testi mostrati (messaggi della busta, errori).
   */
  const LUNGHEZZA = 200;

  /**
   * Chiavi dei messaggi d'errore che si possono mostrare.
   */
  const CHIAVI_ERRORE = ['details', 'detail', 'message', 'msg', 'error', 'error_description', 'status', 'title'];

  /**
   * Costruttore.
   *
   * @param \Drupal\gephyra\GephyraClient $client
   *   Il client delle API.
   */
  public function __construct(protected GephyraClient $client) {}

  /**
   * Controlla un servizio.
   *
   * @param string $fornitore
   *   Id del fornitore.
   * @param string $servizio
   *   Percorso del servizio, come in GephyraFornitoreInterface::servizi().
   * @param array $parametri
   *   Valori dei parametri: anno, dominio, tipo_dato, giorno.
   *
   * @return array
   *   - servizio, metodo, dati (il corpo o i parametri mandati);
   *   - attivo: TRUE se ha risposto senza errori;
   *   - codice: codice HTTP (0 se il server non risponde);
   *   - errore: messaggio d'errore, oppure NULL;
   *   - dettagli: per gli errori, le voci del messaggio del fornitore;
   *   - forma: busta, lista, oggetto, testo o vuota;
   *   - busta: le voci della busta diverse da data (success, msg, total…);
   *   - totale: numero di record;
   *   - campi: per nome, tipi, compilati, vuoti, assenti (NULL per i campi
   *     dentro una lista) e valori (solo per i campi a codice);
   *   - durata: millisecondi.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   *   Se il fornitore o il servizio non esistono, o mancano le credenziali.
   */
  public function controlla(string $fornitore, string $servizio, array $parametri = []): array {
    $servizi = $this->client->fornitore($fornitore)->servizi();
    if (!isset($servizi[$servizio])) {
      throw new GephyraException(sprintf('Servizio «%s» sconosciuto per il fornitore %s.', $servizio, $fornitore));
    }
    $definizione = $servizi[$servizio];
    $dati = $this->dati($definizione['parametro'], $parametri);

    $esito = [
      'servizio' => $servizio,
      'metodo' => $definizione['metodo'],
      'dati' => $dati,
      'attivo' => FALSE,
      'codice' => 0,
      'errore' => NULL,
      'dettagli' => [],
      'forma' => 'vuota',
      'busta' => [],
      'totale' => 0,
      'campi' => [],
      'durata' => 0,
    ];

    $inizio = microtime(TRUE);
    try {
      $risposta = $this->client->risposta($definizione['metodo'], $servizio, $dati, $fornitore);
    }
    catch (GephyraException $e) {
      $esito['durata'] = (int) round((microtime(TRUE) - $inizio) * 1000);
      $esito['codice'] = (int) $e->getCode();
      $esito['errore'] = $e->getMessage();
      $precedente = $e->getPrevious();
      if ($precedente instanceof RequestException && $precedente->hasResponse()) {
        $esito['dettagli'] = $this->dettagliErrore((string) $precedente->getResponse()->getBody());
      }
      return $esito;
    }
    $esito['durata'] = (int) round((microtime(TRUE) - $inizio) * 1000);
    $esito['codice'] = $risposta->getStatusCode();
    $esito['attivo'] = TRUE;

    $corpo = (string) $risposta->getBody();
    $json = json_decode($corpo, TRUE);
    if (json_last_error() !== JSON_ERROR_NONE) {
      $esito['forma'] = trim($corpo) === '' ? 'vuota' : 'testo';
      $esito['busta'] = ['caratteri' => mb_strlen($corpo)];
      return $esito;
    }

    $record = [];
    if (is_array($json) && array_is_list($json)) {
      $esito['forma'] = $json ? 'lista' : 'vuota';
      $record = $json;
    }
    elseif (is_array($json) && isset($json['data']) && is_array($json['data']) && array_is_list($json['data'])) {
      $esito['forma'] = 'busta';
      $record = $json['data'];
      foreach ($json as $chiave => $valore) {
        if ($chiave !== 'data') {
          $esito['busta'][$chiave] = $this->breve($valore);
        }
      }
    }
    elseif (is_array($json)) {
      $esito['forma'] = 'oggetto';
      $record = [$json];
    }
    else {
      $esito['forma'] = 'testo';
      $esito['busta'] = ['tipo' => gettype($json)];
    }

    $esito['totale'] = count($record);
    $esito['campi'] = $this->analizza($record, $definizione['campi_codice']);
    return $esito;
  }

  /**
   * Il corpo (POST) o i parametri (GET) da mandare al servizio.
   */
  protected function dati(?string $parametro, array $parametri): array {
    return match ($parametro) {
      'anno' => ['anno' => (int) ($parametri['anno'] ?? static::annoScolastico())],
      'dominio' => ['dominio' => (string) ($parametri['dominio'] ?? '')],
      'tipo_dato' => ['tipoDato' => (string) ($parametri['tipo_dato'] ?? 'C')],
      'giorno' => ['giorno' => (string) ($parametri['giorno'] ?? date('Y-m-d'))],
      default => [],
    };
  }

  /**
   * Anno di inizio dell'anno scolastico in corso (da settembre).
   */
  public static function annoScolastico(?int $adesso = NULL): int {
    $adesso ??= time();
    $anno = (int) date('Y', $adesso);
    return (int) date('n', $adesso) >= 9 ? $anno : $anno - 1;
  }

  /**
   * Conta, per ogni campo dei record, compilati, vuoti e assenti.
   *
   * @param array $record
   *   I record restituiti.
   * @param string[] $campi_codice
   *   I campi di cui contare anche i valori.
   */
  protected function analizza(array $record, array $campi_codice): array {
    $campi = [];
    foreach ($record as $uno) {
      if (!is_array($uno) || array_is_list($uno)) {
        $this->conta($campi, '(elemento)', $uno, FALSE, $campi_codice, 0);
        continue;
      }
      $this->percorri($campi, '', $uno, FALSE, $campi_codice, 0);
    }
    $totale = count($record);
    foreach ($campi as &$campo) {
      $campo['assenti'] = $campo['in_lista'] ? NULL : $totale - $campo['compilati'] - $campo['vuoti'];
      ksort($campo['tipi']);
      if ($campo['valori'] !== NULL) {
        arsort($campo['valori']);
      }
      unset($campo['in_lista']);
    }
    ksort($campi);
    return $campi;
  }

  /**
   * Scende in un oggetto (array associativo) e conta i suoi campi.
   */
  protected function percorri(array &$campi, string $prefisso, array $oggetto, bool $in_lista, array $campi_codice, int $livello): void {
    foreach ($oggetto as $chiave => $valore) {
      $nome = $prefisso . $chiave;
      $this->conta($campi, $nome, $valore, $in_lista, $campi_codice, $livello);
      if (!is_array($valore) || !$valore || $livello + 1 >= static::PROFONDITA) {
        continue;
      }
      if (!array_is_list($valore)) {
        $this->percorri($campi, $nome . '.', $valore, $in_lista, $campi_codice, $livello + 1);
      }
      else {
        foreach ($valore as $elemento) {
          if (is_array($elemento) && $elemento && !array_is_list($elemento)) {
            $this->percorri($campi, $nome . '[].', $elemento, TRUE, $campi_codice, $livello + 1);
          }
        }
      }
    }
  }

  /**
   * Conta un valore nel suo campo.
   */
  protected function conta(array &$campi, string $nome, mixed $valore, bool $in_lista, array $campi_codice, int $livello): void {
    $campi[$nome] ??= [
      'tipi' => [],
      'compilati' => 0,
      'vuoti' => 0,
      'in_lista' => $in_lista,
      'valori' => in_array($nome, $campi_codice, TRUE) ? [] : NULL,
    ];
    $tipo = match (TRUE) {
      $valore === NULL => 'null',
      is_bool($valore) => 'booleano',
      is_int($valore), is_float($valore) => 'numero',
      is_string($valore) => 'testo',
      is_array($valore) && array_is_list($valore) => 'lista',
      default => 'oggetto',
    };
    $vuoto = $valore === NULL || $valore === [] || (is_string($valore) && trim($valore) === '');
    if (!$vuoto) {
      $campi[$nome]['tipi'][$tipo] = ($campi[$nome]['tipi'][$tipo] ?? 0) + 1;
    }
    $campi[$nome][$vuoto ? 'vuoti' : 'compilati']++;
    if ($campi[$nome]['valori'] !== NULL) {
      $chiave = $vuoto ? '(vuoto)' : (is_scalar($valore) ? (string) $valore : '(' . $tipo . ')');
      $campi[$nome]['valori'][$chiave] = ($campi[$nome]['valori'][$chiave] ?? 0) + 1;
    }
  }

  /**
   * Le voci del messaggio d'errore del fornitore che si possono mostrare.
   */
  protected function dettagliErrore(string $corpo): array {
    $json = json_decode($corpo, TRUE);
    if (!is_array($json)) {
      return ['risposta' => trim($corpo) === '' ? 'vuota' : sprintf('non JSON, %d caratteri', mb_strlen($corpo))];
    }
    $dettagli = [];
    foreach (static::CHIAVI_ERRORE as $chiave) {
      if (isset($json[$chiave]) && is_scalar($json[$chiave])) {
        $dettagli[$chiave] = $this->breve($json[$chiave]);
      }
    }
    // La traccia dell'errore sul server del fornitore: la prima riga dice di
    // solito la causa (classe dell'eccezione e messaggio). Il resto no.
    if (isset($json['stack'])) {
      $traccia = $json['stack'];
      while (is_array($traccia) && $traccia) {
        $traccia = reset($traccia);
      }
      $righe = is_scalar($traccia) ? array_filter(array_map('trim', preg_split('/\R/', (string) $traccia))) : [];
      $dettagli['stack (prima riga)'] = $righe ? $this->breve(reset($righe)) : '(vuoto)';
    }
    $altre = array_diff(array_keys($json), static::CHIAVI_ERRORE, ['stack']);
    if ($altre) {
      $dettagli['altre voci'] = implode(', ', $altre);
    }
    return $dettagli;
  }

  /**
   * Un valore della busta o dell'errore, accorciato.
   */
  protected function breve(mixed $valore): string {
    if (is_bool($valore)) {
      return $valore ? 'true' : 'false';
    }
    if ($valore === NULL) {
      return 'null';
    }
    if (is_array($valore)) {
      return sprintf('(%s di %d voci)', array_is_list($valore) ? 'lista' : 'oggetto', count($valore));
    }
    $testo = (string) $valore;
    return mb_strlen($testo) > static::LUNGHEZZA ? mb_substr($testo, 0, static::LUNGHEZZA) . '…' : $testo;
  }

}
