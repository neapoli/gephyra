<?php

namespace Drupal\gephyra;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\gephyra\Exception\GephyraException;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Chiamate alle API del fornitore: token OAuth2, richieste, errori.
 *
 * Le credenziali stanno solo in settings.php, nella forma che il fornitore
 * chiede (client ID e secret per OAuth2, oppure un token fisso):
 * @code
 * $settings['gephyra']['argo'] = [
 *   'client_id' => '…',
 *   'client_secret' => '…',
 * ];
 * $settings['gephyra']['nuvola'] = [
 *   'token' => '…',
 * ];
 * @endcode
 * Nel registro vanno solo fornitore, operazione e codice HTTP: mai
 * credenziali, token o dati restituiti, che sono dati personali.
 */
class GephyraClient {

  use StringTranslationTrait;

  /**
   * Secondi tolti alla durata del token, per non usarlo mentre scade.
   */
  const MARGINE_TOKEN = 60;

  /**
   * Costruttore.
   *
   * @param \Drupal\gephyra\GephyraFornitoreManager $fornitoreManager
   *   I fornitori dichiarati dai sottomoduli.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   La configurazione.
   * @param \GuzzleHttp\ClientInterface $httpClient
   *   Il client HTTP.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   La cache, per il token.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   L'ora.
   * @param \Psr\Log\LoggerInterface $logger
   *   Il canale di registro gephyra.
   */
  public function __construct(
    protected GephyraFornitoreManager $fornitoreManager,
    protected ConfigFactoryInterface $configFactory,
    protected ClientInterface $httpClient,
    protected CacheBackendInterface $cache,
    protected TimeInterface $time,
    protected LoggerInterface $logger,
  ) {}

  /**
   * Il fornitore indicato, oppure quello scelto nelle impostazioni.
   *
   * @param string|null $id
   *   Id del fornitore; NULL per quello attivo.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   *   Se non ce n'è uno scelto o il suo sottomodulo non è attivo.
   */
  public function fornitore(?string $id = NULL): GephyraFornitoreInterface {
    $id ??= (string) $this->configFactory->get('gephyra.settings')->get('fornitore');
    if ($id === '') {
      throw new GephyraException((string) $this->t('Nessun fornitore scelto nelle impostazioni di Gephýra.'));
    }
    if (!$this->fornitoreManager->hasDefinition($id)) {
      throw new GephyraException((string) $this->t('Il fornitore «@id» non è disponibile: il suo sottomodulo non è attivo.', ['@id' => $id]));
    }
    return $this->fornitoreManager->createInstance($id);
  }

  /**
   * Dice se in settings.php ci sono le credenziali del fornitore.
   */
  public function haCredenziali(string $id): bool {
    return $this->fornitoreManager->hasDefinition($id)
      && $this->credenziali($this->fornitoreManager->createInstance($id)) !== NULL;
  }

  /**
   * Token valido per il fornitore, dalla cache o chiesto di nuovo.
   *
   * @param \Drupal\gephyra\GephyraFornitoreInterface $fornitore
   *   Il fornitore.
   * @param bool $rinnova
   *   TRUE per chiederne uno nuovo anche se in cache ce n'è uno.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   */
  public function token(GephyraFornitoreInterface $fornitore, bool $rinnova = FALSE): string {
    $id = $fornitore->getPluginId();
    $credenziali = $this->credenziali($fornitore);
    if ($credenziali === NULL) {
      throw new GephyraException((string) $this->t('Mancano le credenziali di @fornitore in settings.php.', ['@fornitore' => $fornitore->label()]));
    }
    // Il token fisso si usa così com'è: non c'è niente da chiedere.
    if ($fornitore->tipoCredenziali() === 'token') {
      return $credenziali['token'];
    }

    // L'impronta delle credenziali nella chiave fa sì che, cambiandole in
    // settings.php, il token vecchio non venga più usato.
    $cid = 'gephyra:token:' . $id . ':' . substr(hash('sha256', $credenziali['client_id'] . "\0" . $credenziali['client_secret']), 0, 16);
    if (!$rinnova && ($cache = $this->cache->get($cid))) {
      return $cache->data;
    }

    $form = ['grant_type' => 'client_credentials'];
    if ($fornitore->scope() !== '') {
      $form['scope'] = $fornitore->scope();
    }
    $opzioni = ['timeout' => $this->timeout()];
    if ($fornitore->autenticazioneToken() === 'post') {
      $form['client_id'] = $credenziali['client_id'];
      $form['client_secret'] = $credenziali['client_secret'];
    }
    else {
      // OAuth2 (RFC 6749, 2.3.1) vuole client ID e secret codificati come in
      // un modulo prima di comporre l'intestazione Basic.
      $opzioni['auth'] = [urlencode($credenziali['client_id']), urlencode($credenziali['client_secret'])];
    }
    $opzioni['form_params'] = $form;

    $risposta = $this->invia($fornitore, 'POST', $fornitore->tokenUrl(), $opzioni, (string) $this->t('richiesta del token'));
    $dati = json_decode((string) $risposta->getBody(), TRUE);
    if (!is_array($dati) || empty($dati['access_token']) || !is_string($dati['access_token'])) {
      $this->logger->error('@fornitore: la risposta alla richiesta del token non contiene un token.', ['@fornitore' => $fornitore->label()]);
      throw new GephyraException((string) $this->t('@fornitore non ha restituito un token.', ['@fornitore' => $fornitore->label()]));
    }

    $durata = isset($dati['expires_in']) ? (int) $dati['expires_in'] : 300;
    if ($durata > self::MARGINE_TOKEN) {
      $this->cache->set($cid, $dati['access_token'], $this->time->getRequestTime() + $durata - self::MARGINE_TOKEN);
    }
    return $dati['access_token'];
  }

  /**
   * Chiama un servizio del fornitore e restituisce la risposta decodificata.
   *
   * @param string $metodo
   *   'GET' o 'POST'.
   * @param string $percorso
   *   Percorso del servizio, relativo all'indirizzo di base del fornitore.
   * @param array $dati
   *   Per GET i parametri dell'indirizzo, per POST il corpo JSON.
   * @param string|null $id
   *   Id del fornitore; NULL per quello attivo.
   *
   * @return mixed
   *   La risposta JSON decodificata, oppure il testo se non è JSON.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   */
  public function richiesta(string $metodo, string $percorso, array $dati = [], ?string $id = NULL): mixed {
    $corpo = (string) $this->risposta($metodo, $percorso, $dati, $id)->getBody();
    $json = json_decode($corpo, TRUE);
    return json_last_error() === JSON_ERROR_NONE ? $json : $corpo;
  }

  /**
   * Chiama un servizio del fornitore e restituisce la risposta HTTP.
   *
   * Come richiesta(), ma lascia il codice e il corpo così come arrivano.
   *
   * @param string $metodo
   *   'GET' o 'POST'.
   * @param string $percorso
   *   Percorso del servizio, relativo all'indirizzo di base del fornitore.
   * @param array $dati
   *   Per GET i parametri dell'indirizzo, per POST il corpo JSON.
   * @param string|null $id
   *   Id del fornitore; NULL per quello attivo.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   *   Se il servizio risponde con un errore: il codice HTTP è il codice
   *   dell'eccezione.
   */
  public function risposta(string $metodo, string $percorso, array $dati = [], ?string $id = NULL): ResponseInterface {
    $fornitore = $this->fornitore($id);
    $url = $fornitore->baseUrl() . '/' . ltrim($percorso, '/');
    $metodo = strtoupper($metodo);

    $opzioni = [
      'timeout' => $this->timeout(),
      // Preferisce JSON, ma alcuni servizi (la versione di Argo) rispondono
      // solo in testo e con un Accept troppo stretto danno 406.
      'headers' => ['Accept' => 'application/json, text/plain;q=0.9, */*;q=0.8'],
    ];
    if ($metodo === 'GET') {
      if ($dati) {
        $opzioni['query'] = $dati;
      }
    }
    else {
      $opzioni['json'] = $dati ?: new \stdClass();
    }

    // Con un token OAuth2 scaduto prima del previsto il fornitore risponde
    // 401: in quel caso si chiede un token nuovo e si riprova una volta sola.
    // Un token fisso non si rinnova, quindi il 401 è subito un errore.
    $tentativi = $fornitore->tipoCredenziali() === 'oauth2' ? [FALSE, TRUE] : [TRUE];
    foreach ($tentativi as $rinnova) {
      $opzioni['headers'] = $fornitore->intestazioniToken($this->token($fornitore, $rinnova)) + $opzioni['headers'];
      $risposta = $this->invia($fornitore, $metodo, $url, $opzioni, $percorso, $rinnova ? [] : [401]);
      if ($risposta->getStatusCode() !== 401) {
        break;
      }
    }
    return $risposta;
  }

  /**
   * Legge un indirizzo pubblico del fornitore, senza credenziali.
   *
   * Per i servizi aperti a tutti, come il feed RSS delle circolari di
   * Nuvola. Il contenuto non finisce nel registro.
   *
   * @param string $url
   *   L'indirizzo completo.
   * @param string $operazione
   *   Cosa si sta leggendo, per il registro e il messaggio.
   * @param string|null $id
   *   Id del fornitore; NULL per quello attivo.
   * @param array $opzioni
   *   Altre opzioni di Guzzle, ad esempio un barattolo di cookie per le
   *   pagine che tengono lo stato nella sessione.
   *
   * @return string
   *   Il corpo della risposta.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   */
  public function pubblico(string $url, string $operazione, ?string $id = NULL, array $opzioni = []): string {
    $fornitore = $this->fornitore($id);
    $risposta = $this->invia($fornitore, 'GET', $url, $opzioni + ['timeout' => $this->timeout()], $operazione);
    return (string) $risposta->getBody();
  }

  /**
   * Prova il collegamento: token, poi la chiamata di prova del fornitore.
   *
   * Se le credenziali sono facoltative e mancano, si fa solo la prova.
   *
   * @param string|null $id
   *   Id del fornitore; NULL per quello attivo.
   *
   * @return string
   *   Esito da mostrare.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   */
  public function prova(?string $id = NULL): string {
    $fornitore = $this->fornitore($id);
    if ($fornitore->credenzialiObbligatorie() || $this->credenziali($fornitore) !== NULL) {
      $this->token($fornitore, TRUE);
    }
    return $fornitore->prova($this);
  }

  /**
   * Le credenziali del fornitore da settings.php, o NULL se mancano.
   *
   * @return array{client_id: string, client_secret: string}|array{token: string}|null
   *   Client ID e secret per OAuth2, il token per i fornitori a token fisso.
   */
  protected function credenziali(GephyraFornitoreInterface $fornitore): ?array {
    $tutte = Settings::get('gephyra', []);
    $id = $fornitore->getPluginId();
    if ($fornitore->tipoCredenziali() === 'token') {
      $token = $tutte[$id]['token'] ?? '';
      return is_string($token) && $token !== '' ? ['token' => $token] : NULL;
    }
    $client_id = $tutte[$id]['client_id'] ?? '';
    $client_secret = $tutte[$id]['client_secret'] ?? '';
    if (!is_string($client_id) || !is_string($client_secret) || $client_id === '' || $client_secret === '') {
      return NULL;
    }
    return ['client_id' => $client_id, 'client_secret' => $client_secret];
  }

  /**
   * Manda la richiesta e trasforma ogni errore in una GephyraException.
   *
   * @param \Drupal\gephyra\GephyraFornitoreInterface $fornitore
   *   Il fornitore, per il registro.
   * @param string $metodo
   *   Il metodo HTTP.
   * @param string $url
   *   L'indirizzo.
   * @param array $opzioni
   *   Le opzioni di Guzzle.
   * @param string $operazione
   *   Cosa si sta facendo, per il registro e il messaggio.
   * @param int[] $codici_ammessi
   *   Codici di errore da restituire invece di sollevare l'eccezione.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   */
  protected function invia(GephyraFornitoreInterface $fornitore, string $metodo, string $url, array $opzioni, string $operazione, array $codici_ammessi = []) {
    try {
      return $this->httpClient->request($metodo, $url, $opzioni);
    }
    catch (RequestException $e) {
      $codice = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 0;
      if ($codice && in_array($codice, $codici_ammessi, TRUE)) {
        return $e->getResponse();
      }
      // Il messaggio di Guzzle riporta parte della risposta: non si registra.
      $this->logger->error('@fornitore: @operazione non riuscita (HTTP @codice).', [
        '@fornitore' => $fornitore->label(),
        '@operazione' => $operazione,
        '@codice' => $codice ?: '-',
      ]);
      throw new GephyraException((string) $this->t('@fornitore: @operazione non riuscita (HTTP @codice).', [
        '@fornitore' => $fornitore->label(),
        '@operazione' => $operazione,
        '@codice' => $codice ?: '-',
      ]), $codice, $e);
    }
    catch (ConnectException $e) {
      $this->logger->error('@fornitore: @operazione, server non raggiungibile.', [
        '@fornitore' => $fornitore->label(),
        '@operazione' => $operazione,
      ]);
      throw new GephyraException((string) $this->t('@fornitore: @operazione, server non raggiungibile.', [
        '@fornitore' => $fornitore->label(),
        '@operazione' => $operazione,
      ]), 0, $e);
    }
    catch (GuzzleException $e) {
      $this->logger->error('@fornitore: @operazione non riuscita.', [
        '@fornitore' => $fornitore->label(),
        '@operazione' => $operazione,
      ]);
      throw new GephyraException((string) $this->t('@fornitore: @operazione non riuscita.', [
        '@fornitore' => $fornitore->label(),
        '@operazione' => $operazione,
      ]), 0, $e);
    }
  }

  /**
   * Tempo massimo di attesa delle chiamate, in secondi.
   */
  protected function timeout(): int {
    return max(5, (int) ($this->configFactory->get('gephyra.settings')->get('timeout') ?: 30));
  }

}
