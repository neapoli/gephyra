# Gephýra

Gephýra (dal greco «ponte») collega il sito della scuola ai **gestionali e registri elettronici** usati dalla segreteria (Argo, Nuvola, Axios e altri) tramite le API e i servizi pubblici che i fornitori mettono a disposizione.

## Moduli

| Modulo | Contiene |
|---|---|
| `gephyra` | parte comune: impostazioni, credenziali (OAuth2 o token fisso), chiamate alle API e agli indirizzi pubblici, registro degli errori, `drush gephyra:prova` |
| `gephyra_argo` | fornitore Argo: API di interoperabilità AgID di Argo Software (token su `auth.portaleargo.it` con scope `agid`, intestazione Basic) |
| `gephyra_nuvola` | fornitore Nuvola di Madisoft: feed RSS pubblico delle circolari (senza credenziali), `drush gephyra-nuvola:feed`; token facoltativo per le [API](https://supporto.madisoft.it/portal/it/kb/articles/nuvola-api), mandato nell'intestazione `token` |

Ogni fornitore è un plugin `GephyraFornitore` dichiarato dal proprio sottomodulo in `src/Plugin/GephyraFornitore`: sa che credenziali servono (e se sono obbligatorie), come si mandano e dove chiamare i servizi. Il resto del sito usa solo il servizio `gephyra.client`, senza sapere quale fornitore c'è dietro.

## Credenziali

Le credenziali delle API (client ID e secret, oppure un token fisso) sono rilasciate dal fornitore a ciascuna scuola e danno accesso ai dati personali di alunni e personale: **non vanno mai scritte nel codice, nella configurazione esportata o in Git**. Si scrivono nel `settings.php` del sito (o in `settings.local.php`), con l'id del fornitore come chiave:

```php
$settings['gephyra']['argo'] = [
  'client_id' => '…',
  'client_secret' => '…',
];
$settings['gephyra']['nuvola'] = [
  'token' => '…',
];
```

La pagina delle impostazioni dice solo se ci sono, senza mostrarle. Nel registro di Drupal (canale `gephyra`) finiscono solo fornitore, servizio e codice HTTP degli errori: mai credenziali, token o dati restituiti.

## Nuvola: feed delle circolari

Nuvola ha lo stesso indirizzo per tutte le scuole (`nuvola.madisoft.it`): cambiano solo il codice meccanografico dell'istituto e i numeri delle bacheche. In cima alle impostazioni di Nuvola si indicano quindi il **codice meccanografico** (dieci lettere e cifre, ad esempio `LCIS01200Q`) e il **numero della bacheca delle circolari** (alla Fiocchi 2, si legge in `…/bacheca/<codice>/2/IN_PUBBLICAZIONE/0/show`); il feed si costruisce da questi due (`https://nuvola.madisoft.it/feed/<codice>/rss/<bacheca>`) e la pagina lo mostra. L'aggiornamento 10006 li ricava dall'indirizzo del feed inserito prima. Sotto ci sono le sezioni richiudibili Circolari, Notizie, Finanziamenti e Bacheca sindacale, aperte quando la loro importazione è attiva. Il feed dà per ogni voce solo titolo, link al documento, data, id e voce del titolario; nella stessa bacheca Nuvola pubblica anche avvisi e bandi, che si distinguono per il titolario (impostabile, predefinito `UNICO`). `drush gephyra-nuvola:feed [--tutte]` elenca le voci senza importarle.

### Importazione

Con «Importa col cron le circolari nuove» attivo, a ogni cron le circolari del feed pubblicate dalla data di partenza (impostabile) vengono create sul sito **già pubblicate e promosse in prima pagina**:

| Campo | Valore |
|---|---|
| titolo, abstract | oggetto della circolare (feed), solo con la prima lettera maiuscola |
| data | data di pubblicazione su Nuvola (feed) |
| numero | «Numero registro» della tabella della bacheca; se non si trova, la circolare si importa senza numero e c'è un avviso nel registro |
| anno scolastico | dalla data (da settembre), termine cercato per nome |
| argomento, tipologia, destinatari | termini indicati per nome nelle impostazioni (predefiniti «Circolari», «Senza richiesta di presa visione», «Tutta la popolazione»); se uno manca non si importa nulla |
| allegati | tutti i file della pagina del documento, con il nome leggibile: i PDF (link di anteprima) e gli altri file, come Word o RTF (link di scaricamento); si salta la segnatura di protocollo (`segnatura*.xml`) e i file con un'estensione non ammessa dal campo, con un avviso nel registro; se la pagina non si legge si riprova al cron successivo |
| testo | quello predefinito del tipo di contenuto |
| autore | utente indicato nelle impostazioni (predefinito admin) |

Con «Importa come notizie le voci che non sono circolari» attivo (sezione propria nelle impostazioni), le voci con un altro titolario diventano **notizie** pubblicate e promosse: titolo e abstract dall'oggetto, data di Nuvola, tipologia e argomento impostabili (predefiniti «Le notizie», «Notizie»), testo fisso impostabile (il corpo è obbligatorio), autore e data di partenza propri, file in un paragrafo «Allegati» di `field_extra_info`. Si possono escludere voci del titolario (una per riga). Con «Togli la pubblicazione alla data di archiviazione di Nuvola» (attiva di partenza) la «Data archiviazione» della pagina del documento diventa la spubblicazione programmata di **Scheduler** (`unpublish_on`, ore 00:00): serve Scheduler attivo e abilitato a spubblicare le notizie, altrimenti la notizia resta pubblicata e c'è un avviso nel registro. Solo per le notizie: le circolari restano come archivio.

Ogni voce importata si ricorda per id Nuvola (key-value `gephyra_nuvola.importate`) e non si importa più, nemmeno se la circolare viene cancellata dal sito; una circolare già presente con lo stesso numero e anno scolastico viene collegata e non ricreata. Le mail delle prese visione non partono. `drush gephyra-nuvola:importa [--prova] [--solo=circolari|notizie]` fa lo stesso dal terminale: senza `--solo` tratta i tipi attivi nelle impostazioni, con `--solo` quel tipo anche se è spento; con `--prova` non scarica e non salva nulla.

Fino al 20/11/2026 l'importazione leggeva solo i link di anteprima, che Nuvola dà ai PDF: Word, RTF e gli altri file restavano su Nuvola. `drush gephyra-nuvola:completa-allegati [--prova]` rilegge la pagina di ogni contenuto creato dall'importazione e aggiunge i file mancanti (confronto per nome), con una nuova revisione; non tocca le circolari soltanto collegate, che erano già sul sito. I file con un'estensione non ammessa dal campo sono indicati nell'esito e non si aggiungono. Si può rilanciare: chi è completo resta com'è.

### Finanziamenti

Su Nuvola ogni progetto finanziato (PNRR, PON, POC, PN 2021-2027…) ha di solito una sua bacheca, con determine, decreti e certificati. Queste bacheche **non hanno un feed**: si legge la pagina pubblica «ricerca nell'intera bacheca» (`/bacheca-digitale/bacheca/ricerca/<codice>/<numero>/show`), dieci documenti per pagina. Nuvola tiene la pagina nella sessione, quindi ogni pagina si chiede con un cookie nuovo.

Nelle impostazioni, sezione «Finanziamenti», si indicano i numeri delle bacheche (`7-11, 14-22`). Il codice della scuola è quello in cima alle impostazioni. Alla prima lettura di una bacheca si crea un **Finanziamento in bozza**:

| campo | da dove |
|---|---|
| titolo, descrizione breve | titolo della bacheca, con la sola iniziale maiuscola (sigle e codici restano) |
| codice CUP | dai PDF: il CUP scritto dopo l'etichetta «CUP» che compare più spesso |
| codice dell'intervento | dai PDF: `M4C1I3.2-2022-962-P-18966`, `13.1.1A-FESRPON-LO-2021-279`… (il più frequente) |
| importo finanziato | dai PDF, solo dal decreto di assunzione in bilancio (oggetto con «assunzione» o «bilancio»): la cifra più alta |
| data di inizio | data di registro del documento più vecchio della bacheca |
| tipologia | dal titolo e dal codice: PNRR, PN 2021-2027, PON 2014/2020 (anche POC), Erasmus+, POR; altrimenti quella delle impostazioni |
| persona e struttura responsabile, stato, argomento, descrizione | impostazioni |

Ogni documento di Nuvola diventa un **Documento pubblicato**, che la pagina del Finanziamento elenca da sola (vista `correlati_finanziamento`):

| campo del Documento | da dove |
|---|---|
| titolo, descrizione breve, descrizione | oggetto, con la sola iniziale maiuscola |
| allegati | i file del documento; un file solo ha come descrizione il titolo, più file il loro nome senza `-` e `_` |
| finanziamenti correlati | il Finanziamento della bacheca |
| tipologia | dalle parole dell'oggetto, prima regola che vale: bilancio → Bilancio, graduatoria → Graduatorie, verbale → Verbale, convocazione → Convocazioni, delibera → Delibera, determina/decisione a contrarre → Determine negoziali (se il termine c'è sul sito, altrimenti Bandi e gare), oggetto che comincia con incarico/conferimento/contratto (anche dopo «Decreto», «Determina») → Contratti e convenzioni, avviso/selezione/determina/disciplinare/aggiudicazione/commissione… → Bandi e gare, incarico/contratto/nomina → Contratti e convenzioni; altrimenti quella delle impostazioni (predefinita «Documento programmatico») |
| data e numero di protocollo | colonne «Data numero di registro» e «Numero registro» |
| anno scolastico | dalla data, se il termine c'è |
| CIG | dall'oggetto, se scritto dopo «CIG» |
| argomento, ufficio responsabile | impostazioni; la licenza è quella predefinita del campo |

CUP e importo vanno controllati prima di pubblicare; quando non si trovano c'è un avviso nel registro. I documenti che compaiono dopo diventano nuovi Documenti, anche a Finanziamento pubblicato. Se sul sito c'è già un Finanziamento con lo stesso CUP, i Documenti si collegano a quello e i suoi campi non si toccano. Un Finanziamento o un Documento cancellato dal sito non si ricrea; un documento senza file ammessi non diventa Documento (avviso nel registro). Il cron importa al massimo «Documenti al massimo per ogni cron» (predefinito 20) per giro; key-value `gephyra_nuvola.finanziamenti` (bacheca → nid) e `gephyra_nuvola.documenti_finanziamenti` (id Nuvola → nid del Documento).

`drush gephyra-nuvola:finanziamenti [--prova] [--bacheche=7,15-22] [--limite=N]` fa lo stesso dal terminale, senza limite e anche con l'importazione spenta; con `--prova` legge i PDF di ogni bacheca nuova per mostrare i dati trovati (e quanti PDF ha letto), ma non salva nulla.

I PDF si leggono dal documento più vecchio e ci si ferma appena trovati CUP e importo, comunque entro i primi dieci documenti: di solito basta il decreto di assunzione in bilancio, che è fra i primi. Il codice dell'intervento si prende da quello che si è letto, quindi a volte manca.

Il testo dei PDF si legge con la libreria **smalot/pdfparser** (PHP puro), da aggiungere al `composer.json` del sito (`composer require smalot/pdfparser`; in sviluppo è in `composer.custom.json`). Senza la libreria i finanziamenti si importano lo stesso, con CUP, codice e importo da compilare a mano. Si leggono solo i PDF con testo: scansioni e buste di firma `.p7m` no. I file con un'estensione non ammessa dal campo Allegati del Documento si saltano con un avviso: le estensioni si leggono dal campo a ogni importazione (in Ouitoulía di base mancano `.doc`, `.docx`, `.p7m`, `.xml`; si aggiungono dalle impostazioni del campo).

Le bacheche importate con la prima versione (documenti come paragrafi del Finanziamento) si rifanno con lo script `rifai_finanziamenti_nuvola.php` della cartella degli script: cancella Finanziamento, file e memoria dell'importazione, solo se nessuno li ha modificati a mano.

### Bacheca sindacale

Anche la bacheca sindacale non ha un feed e si legge dalla pagina pubblica. Nelle impostazioni, sezione «Bacheca sindacale», si indicano il numero della bacheca (alla Fiocchi 5) e la data da cui importare. Ogni documento, di qualsiasi sottosezione (comunicazioni sindacali, indizione scioperi, assemblee, elezioni RSU), diventa una **Notizia pubblicata e non promossa** in prima pagina:

| campo | da dove |
|---|---|
| titolo, descrizione breve | oggetto senza «POSTA CERTIFICATA:», «ANOMALIA MESSAGGIO:», «I:», «R:»…, con la sola iniziale maiuscola (le sigle dei sindacati restano) |
| creata il | data del numero di registro |
| argomento | impostazioni, uno per tutte (predefinito «Bacheca sindacale»: la pagina del sito raccoglie quell'argomento) |
| tipologia, testo, autore | impostazioni |
| informazioni aggiuntive | un paragrafo «Allegati» con i file |
| spubblicazione | con Scheduler, dopo gli anni indicati nelle impostazioni (predefinito 5; 0 = mai). La legge non fissa una durata per la bacheca sindacale: è una scelta della scuola |

I documenti importati si ricordano in `gephyra_nuvola.importate`, come circolari e notizie: `completa-allegati` vale anche per loro. Un documento senza allegati su Nuvola diventa comunque una notizia, con un avviso. `drush gephyra-nuvola:sindacale [--prova]` fa lo stesso dal terminale, anche con l'importazione spenta.

## Uso

- Impostazioni: `/admin/config/services/gephyra` (permesso «Amministrare Gephýra», solo per l'amministratore): fornitore, tempo massimo di attesa, pulsante «Prova collegamento».
- Dal terminale: `drush gephyra:prova [fornitore]`.
- **Controlla un servizio**, nella stessa pagina: si sceglie un servizio (nell'ordine della documentazione del fornitore) e il parametro che chiede (anno, dominio…), e si vede se risponde (codice HTTP, messaggio d'errore) e cosa restituisce: forma della risposta, numero di record e, per ogni campo, quanti record lo hanno compilato, vuoto o assente. Valori solo per i campi a codice dichiarati dal fornitore (per Argo la mansione del personale). Niente viene salvato. Dal terminale: `drush gephyra:controlla argo` elenca i servizi, `drush gephyra:controlla argo personale/anagrafiche --anno=2026` ne controlla uno (opzioni `--dominio`, `--tipo-dato`, `--giorno`).
- Dal codice:

```php
$dati = \Drupal::service('gephyra.client')->richiesta('POST', 'personale/anagrafiche', ['anno' => 2026]);
```
