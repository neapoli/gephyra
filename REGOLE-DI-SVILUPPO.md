# Regole di sviluppo di Gephýra

Punto di partenza per chi lavora sul collegamento del sito della scuola ai
registri elettronici e ai gestionali (Argo, Nuvola, Axios…), in qualunque
progetto Drupal in cui Gephýra sia installato. Il file sta nel repository del
modulo, quindi viaggia con il modulo.

Ultimo aggiornamento: 23/12/2026.

## 1. Regole che valgono sempre

1. **Credenziali solo in `settings.php`** (o `settings.local.php`) del sito:
   ```php
   $settings['gephyra']['argo'] = [
     'client_id' => '…',
     'client_secret' => '…',
   ];
   $settings['gephyra']['nuvola'] = ['token' => '…'];
   ```
   Mai nel codice, nella configurazione esportabile, in Git, nei log, nelle
   issue, nelle chat. Le rilascia il fornitore **a ogni scuola**: danno accesso
   ai dati personali di alunni e personale.
2. **Dati personali**: si guardano solo la struttura e i conteggi, mai nomi o
   codici fiscali, che non si copiano fuori dal sito. Le risposte delle API non
   si salvano su file. Se servono in memoria (per un confronto), vanno tenute
   solo per la richiesta o in cache per poco tempo, mai in tabelle proprie.
   Il registro di Drupal annota solo fornitore, servizio e codice HTTP.
3. **Sola lettura verso il fornitore**: Gephýra legge, non scrive nei registri.
   Le modifiche al sito che derivano da una lettura (utenti, contenuti) si fanno
   dopo un'anteprima, o con impostazioni esplicite spente all'installazione.
4. **Abbinamenti mai automatici sui casi ambigui** (omonimie, codici fiscali
   diversi per la stessa persona): si mostrano e decide una persona.
5. **Le prove si fanno sul sito della scuola**, con una release del modulo
   installata lì: le credenziali sono della scuola, e in locale non ci sono i
   suoi dati. In locale si sviluppa con risposte simulate.
6. **Un passo alla volta**: prima si spiega cosa si vuole fare e quali scelte
   servono, poi si scrive il codice. A fine passo si elencano i file da
   caricare e i comandi da lanciare (`drush updb`, `drush cr`).

## 2. Struttura del modulo

- `gephyra` (principale): plugin `GephyraFornitore` (attributo PHP, manager
  `plugin.manager.gephyra_fornitore`, base `GephyraFornitoreBase`), servizio
  `gephyra.client` (`richiesta($metodo, $percorso, $dati, $id)` per le API con
  credenziali, `pubblico()` per pagine e feed pubblici), token OAuth2 in
  `cache.default`, un nuovo tentativo su 401. Pagina
  `/admin/config/services/gephyra` (permesso `administer gephyra`) con il
  pulsante **Prova collegamento**; `drush gephyra:prova [fornitore]`.
- Un sottomodulo per fornitore: `gephyra_argo`, `gephyra_nuvola`, poi
  `gephyra_axios`… Ogni funzione di sincronizzazione sta nel sottomodulo del
  suo fornitore, o in un sottomodulo per argomento se unisce più fornitori.
- Nuovo fornitore: classe in `src/Plugin/GephyraFornitore/` del sottomodulo,
  con `tokenUrl()`, `scope()`, `autenticazioneToken()` (basic|post),
  `baseUrl()`, `prova()`, `tipoCredenziali()` (oauth2|token),
  `credenzialiObbligatorie()`.

### Convenzioni del codice

- Compatibile con Drupal `^10.3 || ^11 || ^12`, PHP 8.3; hook procedurali
  (niente classi Hook di D11.1, per restare su 10.3).
- Nomi di classi, metodi e testi in italiano; package `Neapoli`, licenza
  AGPL-3.0-only.
- Librerie esterne: in `suggest` del `composer.json` del modulo (sui siti il
  modulo è un clone git, il suo composer.json non viene letto) e nel
  `composer.custom.json` del progetto.
- Installazione con Drupal 11: `config/optional` del modulo viene installata
  **dopo** `hook_install()`. Le entità di configurazione si creano con le API
  delle entità, mai con `configFactory()->getEditable()->setData()`.
- Impostazioni nuove: valore in `config/install`, schema in `config/schema`,
  `hook_update_N` per i siti dove il modulo è già installato.

## 3. Argo Software

- **Swagger**: <https://www.portaleargo.it/argo-api/rest/>
- **Descrittore OpenAPI**: <https://www.portaleargo.it/argo-api/rest/open-api>
  (v2.0.2 al 23/12/2026). Si confronta con questo elenco a ogni ripresa del
  lavoro: se la versione cambia, si guarda cosa è cambiato.
- **Versione senza token**: `GET https://www.portaleargo.it/argo-api/rest/version`
  risponde in testo (`{version=2.0.2}`), quindi serve un `Accept` largo, non
  solo JSON (altrimenti 406).
- **Token**: OAuth2 client credentials,
  `https://auth.portaleargo.it/oauth2/token`, scope obbligatorio `agid`.
  Argo configura i client **solo per `client_secret_basic`**: ID e secret nella
  intestazione Basic, codificati secondo RFC 6749. Con `client_secret_post`
  risponde 401 `invalid_client`, anche se l'openid-configuration lo elenca.
- **Come si ottengono le credenziali**: la scuola chiede ad Argo, via PEC,
  l'autorizzazione all'interoperabilità (API AgID); Argo risponde con client ID
  e secret per quella scuola.
- **Le risposte non sono documentate** nel descrittore: i campi si scoprono solo
  con una chiamata vera.

### Servizi (tutti in sola lettura)

| Servizio | Metodo e corpo | Cosa risulta dalle prove (settembre 2026) |
|---|---|---|
| `personale/anagrafiche` | POST `{anno}` | Busta `{success, msg, total, data}`; record con `id, nome, cognome, codFiscale, email, cellulare, codMansione, desMansione`. **id, codFiscale, email e cellulare sempre null**: solo nome, cognome, mansione. Mansioni A (ATA), B/C/D (Docente, differenza non documentata), S (Direttivo). |
| `didattica/alunniscuola` | POST `{anno}` | Lista semplice, senza busta, di `{nome, cognome, cf}`, tutti valorizzati. **Nessuna classe, sezione, indirizzo o plesso.** |
| `documentale/mittdest` | GET | Busta standard; rubrica del protocollo: `denominazione, cf, telefono, email, email2, pec, indirizzo`. Per nome e cognome ritrova quasi tutto il personale, con cf: è l'unica via per il codice fiscale del personale (con voci doppie e cf diversi da far confermare). |
| `cu/anagrafiche` | GET | `desCognome, desNome, codSesso, datNascita, desComuneNascita, codProvNascita`; niente cf. Non è l'elenco del personale in servizio. |
| `lte/adozioni` | GET | Risposta vuota (`total: 0`), anche con `?anno=`. |
| `portalescuola/utenti`, `argoweb/utenti` | POST `{dominio}` | Articoli dei siti ospitati da Argo; con un sito non Argo: 500 (con dominio https) o 404. |
| `presenze/anagrafiche`, `patrimoniale/anagrafiche` | POST `{anno}` | Non ancora provati. |
| `bilancio/anagrafiche` | POST `{tipoDato: C\|D}` | Non ancora provato. |
| `mad/domande` | POST `{giorno}` | Non ancora provato. |
| `avcp/gare` | GET | Non ancora provato. |

**Cosa manca in Argo**: circolari e bacheca di DidUP o Gecodoc, classi degli
alunni, docenti per classe, codice fiscale ed email del personale. Domande
mandate ad Argo nel settembre 2026: le risposte, quando arrivano, vanno
annotate qui. Ogni nuova scuola va riprovata: i campi vuoti potrebbero
dipendere da come la scuola usa Argo.

### Stato del lavoro con Argo

- Fatto: sottomodulo `gephyra_argo` (token, prova di collegamento).
- Proposto, non ancora fatto: `gephyra_personale`, pagina di sola lettura
  `/admin/people/confronto-argo` che confronta il personale di Argo (con il cf
  dalla rubrica) con gli utenti del sito (campo `field_codice_fiscale` di
  christes). Decisioni ancora da prendere: chi vede la pagina, anno
  predefinito, chi conta come «personale» sul sito.
- Collegato: il modulo Sýmbolon (accesso SPID/CIE) riconosce il personale dal
  codice fiscale: un cf corretto sugli utenti serve anche lì.

## 4. Nuvola (Madisoft)

- Senza credenziali: feed RSS delle circolari
  `https://nuvola.madisoft.it/feed/<codice meccanografico>/rss/<n. bacheca>`
  (il numero della bacheca cambia da scuola a scuola; solo la bacheca delle
  circolari ha il feed). Le altre bacheche si leggono dall'HTML
  `/bacheca-digitale/bacheca/ricerca/<codice>/<n>/show`, 10 righe per pagina;
  Nuvola tiene la pagina nella sessione, quindi serve un CookieJar nuovo.
- PDF dalla pagina del documento: `public-file-preview` per i PDF,
  `public-download-file-from-entity` per gli altri file; `segnatura*.xml` si
  salta.
- Con il token della scuola (intestazione `token`, tenant nel percorso) le API
  ufficiali: documentazione su supporto.madisoft.it (Nuvola API).
- Fatto in `gephyra_nuvola`: circolari, notizie, finanziamenti (Documenti
  collegati al Finanziamento, CUP e importo letti dai PDF con
  `smalot/pdfparser`), bacheca sindacale, spubblicazione con Scheduler,
  completamento allegati. Tutto spento all'installazione. Dettagli nel README.

## 5. Axios e altri

Da fare. Prima di scrivere codice: dove sono le API e il descrittore, come si
ottengono le credenziali, che autenticazione usano, cosa danno davvero (prova
sul sito di una scuola). Poi una sezione qui, come per Argo.

## 6. Da dove ripartire

1. Leggere questo file e il README.
2. Controllare il descrittore OpenAPI di Argo (versione) e le risposte di Argo
   alle domande aperte.
3. Chiedere quale scuola e quale obiettivo: ogni scuola ha le sue credenziali
   e il suo modo di usare il registro.
4. Aggiornare questo file a ogni scoperta (servizio provato, campo vuoto o
   pieno, risposta del fornitore), senza dati personali né nomi di scuole
   legati a credenziali.
