<?php

namespace Drupal\gephyra_argo\Plugin\GephyraFornitore;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\gephyra\Attribute\GephyraFornitore;
use Drupal\gephyra\GephyraClient;
use Drupal\gephyra\GephyraFornitoreBase;

/**
 * Argo Software: API di interoperabilità secondo il modello AgID.
 *
 * Credenziali OAuth2 (client credentials) rilasciate da Argo alla scuola su
 * richiesta; senza lo scope «agid» il token non dà accesso alle API. Il client
 * è configurato da Argo per l'intestazione Basic (client_secret_basic): il
 * secret nel corpo viene rifiutato.
 * Documentazione: https://www.portaleargo.it/argo-api/rest/
 */
#[GephyraFornitore(
  id: 'argo',
  label: new TranslatableMarkup('Argo'),
  description: new TranslatableMarkup('Argo Software: segreteria, didattica, personale.'),
)]
class Argo extends GephyraFornitoreBase {

  /**
   * {@inheritdoc}
   */
  public function tokenUrl(): string {
    return 'https://auth.portaleargo.it/oauth2/token';
  }

  /**
   * {@inheritdoc}
   */
  public function scope(): string {
    return 'agid';
  }

  /**
   * {@inheritdoc}
   */
  public function baseUrl(): string {
    return 'https://www.portaleargo.it/argo-api/rest';
  }

  /**
   * {@inheritdoc}
   *
   * La versione delle API: l'unico servizio che non restituisce dati della
   * scuola.
   */
  public function prova(GephyraClient $client): string {
    $risposta = $client->richiesta('GET', 'version', [], $this->getPluginId());
    // Risponde con un testo del tipo «{version=2.0.2}».
    $versione = is_string($risposta) && preg_match('/version=([\w.\-]+)/', $risposta, $m) ? $m[1] : '?';
    return (string) $this->t('Token ottenuto; API di Argo versione @versione.', ['@versione' => $versione]);
  }

  /**
   * {@inheritdoc}
   *
   * Nell'ordine e con i gruppi della pagina Swagger di Argo
   * (https://www.portaleargo.it/argo-api/rest/, descrittore v2.0.2). I campi
   * a codice sono solo quelli già visti nelle prove: si aggiungono dopo aver
   * controllato il servizio, mai campi con valori personali.
   */
  public function servizi(): array {
    $servizi = [
      'argoweb/utenti' => ['Argo Web Api', 'Lista ultimi articoli argoweb', 'POST', 'dominio'],
      'avcp/gare' => ['Avcp Api', 'Lista gare scuola', 'GET', NULL],
      'bilancio/anagrafiche' => ['Bilancio Api', 'Anagrafiche creditori/debitori scuola', 'POST', 'tipo_dato'],
      'cu/anagrafiche' => [
        'Certificazione Unica Api',
        'Elenco delle anagrafiche dei lavoratori',
        'GET',
        NULL,
        ['codSesso'],
      ],
      'didattica/alunniscuola' => ['Didattica Api', 'Anagrafiche alunni scuola', 'POST', 'anno'],
      'documentale/mittdest' => ['Documentale Api', 'Anagrafiche dei mittenti/destinatari scuola', 'GET', NULL],
      'lte/adozioni' => ['Lte Api', 'Elenco dei libri di testo adottati', 'GET', NULL],
      'mad/domande' => ['Mad Api', 'Elenco delle domande MAD', 'POST', 'giorno'],
      'patrimoniale/anagrafiche' => [
        'Patrimoniale Api',
        'Elenco delle procedure, degli articoli e dei beni',
        'POST',
        'anno',
      ],
      'personale/anagrafiche' => [
        'Personale Api',
        'Anagrafiche dipendenti in servizio',
        'POST',
        'anno',
        ['codMansione', 'desMansione'],
      ],
      'portalescuola/utenti' => ['Portalescuola Api', 'Lista articoli, pon e albo sindacale scuola', 'POST', 'dominio'],
      'presenze/anagrafiche' => ['Presenze Api', 'Anagrafiche dipendenti timbratari', 'POST', 'anno'],
    ];
    $elenco = [];
    foreach ($servizi as $percorso => $s) {
      $elenco[$percorso] = [
        'gruppo' => $s[0],
        'descrizione' => $s[1],
        'metodo' => $s[2],
        'parametro' => $s[3],
        'campi_codice' => $s[4] ?? [],
      ];
    }
    return $elenco;
  }

}
