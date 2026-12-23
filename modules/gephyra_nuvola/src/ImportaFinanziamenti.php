<?php

namespace Drupal\gephyra_nuvola;

use Drupal\Component\Utility\Html;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\gephyra\Exception\GephyraException;
use Drupal\node\NodeInterface;

/**
 * Crea un Finanziamento per ogni bacheca di progetto di Nuvola.
 *
 * Su Nuvola ogni progetto finanziato (PNRR, PON, POC…) ha di solito una sua
 * bacheca, con dentro determine, decreti e certificati. Queste bacheche non
 * hanno un feed: si legge la pagina pubblica «ricerca nell'intera bacheca»,
 * dieci documenti per pagina.
 *
 * Alla prima lettura di una bacheca si crea il Finanziamento in bozza: titolo
 * dalla bacheca, CUP, codice del progetto e importo letti dai PDF (vedi
 * DatiPdf), data di inizio dal primo documento, gli altri campi obbligatori
 * dalle impostazioni. La segreteria controlla e pubblica.
 *
 * Ogni documento di Nuvola diventa un Documento del sito, pubblicato, con i
 * suoi file e il Finanziamento in «Finanziamenti correlati»: la pagina del
 * Finanziamento li elenca da sola. La tipologia del Documento si sceglie dalle
 * parole dell'oggetto (TIPOLOGIE_DOCUMENTO). I documenti che compaiono poi si
 * aggiungono allo stesso modo. Se sul sito c'è già un Finanziamento con lo
 * stesso CUP, i Documenti si collegano a quello.
 */
class ImportaFinanziamenti extends ImportaCircolari {

  /**
   * Bacheca Nuvola => nid del Finanziamento.
   */
  const FINANZIAMENTI = 'gephyra_nuvola.finanziamenti';

  /**
   * Id del documento Nuvola => nid del Documento creato.
   *
   * Un Documento cancellato dalla segreteria non si ricrea.
   */
  const DOCUMENTI = 'gephyra_nuvola.documenti_finanziamenti';

  /**
   * Termine della tipologia secondo il titolo e il codice del progetto.
   *
   * In ordine: vale la prima regola che corrisponde. FSEPN (PN 2021-2027) va
   * prima di PON, perché i codici dei due programmi si somigliano.
   */
  const TIPOLOGIE = [
    '/PNRR|\bM\dC\dI\d/u' => 'PNRR',
    '/FSEPN|FESRPN|\bPN\s*2021|Piano Estate/iu' => 'PN 2021-2027',
    '/\bPON\b|\bPOC\b|FESRPON|FSEPON|FDRPOC|2014\s*[-\/]\s*2020/u' => 'PON 2014/2020',
    '/Erasmus/iu' => 'Erasmus+',
    '/\bPOR\b/u' => 'POR',
  ];

  /**
   * Tipologia del Documento secondo l'oggetto.
   *
   * In ordine: vale la prima regola che corrisponde e il cui termine c'è sul
   * sito. Verbali e convocazioni di una commissione vanno prima dei bandi;
   * determine e decisioni a contrarre sono «Determine negoziali», anche se
   * riguardano un incarico. Un oggetto che comincia con
   * l'incarico («Decreto incarico…», «Conferimento incarico…») è un
   * contratto anche se poi cita l'avviso; altrimenti avvisi e determine
   * vengono prima degli incarichi, perché parlano spesso di «conferimento di
   * incarichi». Senza
   * regola, o se il termine non c'è sul sito, la tipologia delle impostazioni.
   */
  const TIPOLOGIE_DOCUMENTO = [
    '/bilancio/iu' => 'Bilancio',
    '/graduatori/iu' => 'Graduatorie',
    '/verbal/iu' => 'Verbale',
    '/convoca/iu' => 'Convocazioni',
    '/delibera/iu' => 'Delibera',
    '/determin|a contrarre/iu' => 'Determine negoziali',
    '/^(?:(?:decreto|determina)\s+(?:di\s+)?)?(?:incaric|conferiment|affidamento\s+(?:di\s+)?incaric|contratt)/iu' => 'Contratti e convenzioni',
    '/avvis|selezion|reclutament|manifestazione di interesse|disciplinare|aggiudica|\bRDO\b|procedura negoziata|\blott[oi]\b|a contrarre|determin|commission/iu' => 'Bandi e gare',
    '/incaric|contratt|conferiment|nomin/iu' => 'Contratti e convenzioni',
  ];

  /**
   * Legge le bacheche dei finanziamenti e importa i documenti nuovi.
   *
   * @param bool $prova
   *   TRUE per dire solo cosa si farebbe: legge i PDF per mostrare i dati
   *   trovati, ma non salva niente.
   * @param int|null $limite
   *   Quanti documenti importare al massimo in tutto; NULL per tutti. Il cron
   *   ne fa pochi per volta: la prima lettura di una bacheca può contarne
   *   un centinaio, ciascuno con i suoi file.
   * @param int[]|null $bacheche
   *   Le bacheche da leggere; NULL per quelle delle impostazioni.
   *
   * @return array<int, array<string, string>>
   *   Una riga per bacheca.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   *   Se mancano impostazioni o termini.
   */
  public function importaFinanziamenti(bool $prova = FALSE, ?int $limite = NULL, ?array $bacheche = NULL): array {
    $config = $this->configFactory->get('gephyra_nuvola.settings');
    $codice = $this->feedCircolari->codice();
    if ($codice === '') {
      throw new GephyraException((string) $this->t('Nelle impostazioni di Nuvola manca il codice meccanografico della scuola.'));
    }
    $bacheche ??= array_map('intval', (array) $config->get('finanziamenti_bacheche'));
    $termini = $this->terminiFinanziamento();
    if (!$this->entityTypeManager->getStorage('node')->load((int) $config->get('finanziamenti_struttura'))) {
      throw new GephyraException((string) $this->t("Nelle impostazioni di Nuvola manca la struttura responsabile dei finanziamenti."));
    }
    if (!$prova && !DatiPdf::disponibile()) {
      $this->logger->warning('Finanziamenti da Nuvola: la libreria smalot/pdfparser non è installata, CUP, codice e importo non si leggono dai PDF.');
    }

    $righe = [];
    $rimasti = $limite;
    foreach ($bacheche as $numero) {
      if ($rimasti !== NULL && $rimasti <= 0) {
        $righe[] = $this->riga($numero, (string) $this->t('rimandata al prossimo giro'));
        continue;
      }
      try {
        [$riga, $fatti] = $this->importaBacheca($codice, $numero, $termini, $prova, $rimasti);
        $righe[] = $riga;
        if ($rimasti !== NULL) {
          $rimasti -= $fatti;
        }
      }
      catch (GephyraException $e) {
        $this->logger->error('Bacheca Nuvola @n dei finanziamenti non importata: @errore', ['@n' => $numero, '@errore' => $e->getMessage()]);
        $righe[] = $this->riga($numero, (string) $this->t('errore: @errore', ['@errore' => $e->getMessage()]));
      }
    }
    return $righe;
  }

  /**
   * Importa una bacheca.
   *
   * @return array{0: array<string, string>, 1: int}
   *   La riga del resoconto e quanti documenti sono stati importati.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   */
  protected function importaBacheca(string $codice, int $numero, array $termini, bool $prova, ?int $rimasti): array {
    $bacheca = $this->leggiBacheca($codice, $numero);
    $documenti = $bacheca['documenti'];
    $riga = $this->riga($numero, '', $bacheca['titolo']);

    $collegati = $this->keyValue->get(self::DOCUMENTI);
    $nuovi = array_filter($documenti, fn($d) => !$collegati->has($d['guid']));
    $riga['documenti'] = count($nuovi) . '/' . count($documenti);

    $nid = $this->keyValue->get(self::FINANZIAMENTI)->get($numero);
    $nodo = $nid ? $this->entityTypeManager->getStorage('node')->load($nid) : NULL;
    if ($nid && !$nodo) {
      // Cancellato dalla segreteria: non si ricrea, come per le circolari.
      return [['nid' => (string) $nid, 'esito' => (string) $this->t('finanziamento cancellato dal sito, non si ricrea')] + $riga, 0];
    }
    if ($nodo) {
      $riga['nid'] = (string) $nodo->id();
      $riga['cup'] = (string) $nodo->get('field_codice_cup')->value;
    }
    if (!$nuovi) {
      return [['esito' => (string) $this->t('niente di nuovo')] + $riga, 0];
    }

    if ($prova) {
      if ($nodo) {
        return [['esito' => (string) $this->t('@n Documenti da creare', ['@n' => count($nuovi)])] + $riga, 0];
      }
      // Per mostrare i dati si leggono i PDF dal documento più vecchio,
      // fermandosi come nell'importazione vera: vedi RaccoltaDati::basta().
      $dati = new RaccoltaDati();
      foreach ($documenti as $documento) {
        $dati->documento($documento['oggetto']);
        if ($dati->basta()) {
          break;
        }
        foreach ($this->documento($documento['link'])['allegati'] as $allegato) {
          if (preg_match('/\.pdf$/i', $allegato['nome']) && !$dati->basta()) {
            $dati->aggiungi($this->client->pubblico($allegato['url'], (string) $this->t("scaricamento dell'allegato"), 'nuvola'));
          }
        }
      }
      $riga = $this->datiInRiga($dati, $documenti, $bacheca['titolo'], $riga);
      $esistente = $riga['cup'] !== '' ? $this->finanziamentoConCup($riga['cup']) : NULL;
      $riga['esito'] = ($esistente
        ? (string) $this->t('da collegare al finanziamento @nid (stesso CUP)', ['@nid' => $esistente])
        : (string) $this->t('da creare in bozza')) . ' ' . $this->t('(PDF letti: @n)', ['@n' => $dati->pdfLetti()]);
      return [$riga, 0];
    }

    $da_fare = $rimasti === NULL ? $nuovi : array_slice($nuovi, 0, $rimasti, TRUE);
    $config = $this->configFactory->get('gephyra_nuvola.settings');
    $autore = (int) ($config->get('finanziamenti_autore') ?: 1);
    // Prima si scaricano i file: per un Finanziamento da creare i dati si
    // cercano lì, e solo finché servono (vedi RaccoltaDati::basta()).
    $dati = new RaccoltaDati();
    $leggi = fn($nome, $contenuto) => $dati->aggiungi($contenuto);
    $scaricati = [];
    $collegato = FALSE;
    try {
      foreach ($da_fare as $guid => $documento) {
        $dati->documento($documento['oggetto']);
        $allegati = $this->documento($documento['link'])['allegati'];
        $scaricati[$guid] = $this->salvaAllegati($allegati, $autore, 'node.documento.field_allegati', $nodo ? NULL : $leggi);
      }
      if (!$nodo) {
        $riga = $this->datiInRiga($dati, $documenti, $bacheca['titolo'], $riga);
        $esistente = $riga['cup'] !== '' ? $this->finanziamentoConCup($riga['cup']) : NULL;
        if ($esistente) {
          $nodo = $this->entityTypeManager->getStorage('node')->load($esistente);
          $collegato = TRUE;
        }
        else {
          $nodo = $this->nuovoFinanziamento($riga, $bacheca['titolo'], $termini, $autore, $numero);
          $nodo->save();
        }
      }
    }
    catch (\Exception $e) {
      // Niente file orfani se il Finanziamento non c'è.
      foreach (array_merge([], ...array_values($scaricati)) as $f) {
        $f->delete();
      }
      throw $e instanceof GephyraException ? $e : new GephyraException($e->getMessage(), 0, $e);
    }
    $this->keyValue->get(self::FINANZIAMENTI)->set($numero, (int) $nodo->id());

    // Un Documento per ogni documento di Nuvola. Se uno non si salva si va
    // avanti con gli altri: quello si riprova al giro dopo.
    $creati = 0;
    foreach ($da_fare as $guid => $documento) {
      $file = $scaricati[$guid];
      if (!$file) {
        $this->logger->warning('Documento Nuvola @guid «@oggetto» (bacheca @n): nessun file da allegare, Documento non creato.', ['@guid' => $guid, '@oggetto' => $documento['oggetto'], '@n' => $numero]);
        $collegati->set($guid, 0);
        continue;
      }
      try {
        $nuovo = $this->nuovoDocumento($documento, $file, $nodo, $termini, $autore);
        $collegati->set($guid, (int) $nuovo->id());
        $creati++;
      }
      catch (\Exception $e) {
        foreach ($file as $f) {
          $f->delete();
        }
        $this->logger->error('Documento Nuvola @guid «@oggetto» (bacheca @n) non creato: @errore', ['@guid' => $guid, '@oggetto' => $documento['oggetto'], '@n' => $numero, '@errore' => $e->getMessage()]);
      }
    }

    $riga['nid'] = (string) $nodo->id();
    $riga['cup'] = (string) $nodo->get('field_codice_cup')->value;
    $rinviati = count($nuovi) - count($da_fare);
    $esito = match (TRUE) {
      $collegato => $this->t('documenti collegati al finanziamento già sul sito (stesso CUP)'),
      $nid === NULL => $this->t('creato in bozza, documenti'),
      default => $this->t('documenti aggiunti'),
    };
    $riga['esito'] = $esito . ': ' . $creati . (count($da_fare) - $creati ? ' ' . $this->t('(@n saltati, vedi il registro)', ['@n' => count($da_fare) - $creati]) : '') . ($rinviati ? ' ' . $this->t('(altri @n al prossimo giro)', ['@n' => $rinviati]) : '');
    $this->logger->notice('Bacheca Nuvola @n: @esito (nodo @nid).', ['@n' => $numero, '@esito' => $riga['esito'], '@nid' => $nodo->id()]);
    return [$riga, count($da_fare)];
  }

  /**
   * Il Documento di un documento di Nuvola, pubblicato e collegato al progetto.
   *
   * @param array $documento
   *   Il documento letto dalla bacheca.
   * @param \Drupal\file\FileInterface[] $file
   *   I suoi file, già salvati.
   * @param \Drupal\node\NodeInterface $finanziamento
   *   Il Finanziamento.
   * @param array<string, int> $termini
   *   I termini delle impostazioni.
   * @param int $autore
   *   L'autore.
   */
  protected function nuovoDocumento(array $documento, array $file, NodeInterface $finanziamento, array $termini, int $autore): NodeInterface {
    $titolo = $this->maiuscolaIniziale($documento['oggetto']);
    $quando = $documento['data']?->getTimestamp() ?? \Drupal::time()->getRequestTime();
    $anno = $documento['data'] ? $this->termine('anni_scolastici', $this->annoScolastico($documento['data'])) : NULL;
    $cig = preg_match('/\bCIG[\s:.\-n°]*([A-Z0-9]{10})\b/u', $documento['oggetto'], $m) ? $m[1] : NULL;
    $nodo = $this->entityTypeManager->getStorage('node')->create([
      'type' => 'documento',
      'title' => mb_substr($titolo, 0, 255),
      'uid' => $autore,
      'status' => 1,
      'created' => $quando,
      'changed' => $quando,
      'field_abstract' => $titolo,
      'body' => [
        'value' => '<p>' . Html::escape($titolo) . '</p>',
        'format' => filter_default_format($this->entityTypeManager->getStorage('user')->load($autore)),
      ],
      // Un file solo: si vede col titolo del Documento («allegato.pdf» non
      // direbbe niente); più file: ciascuno col suo nome reso leggibile.
      'field_allegati' => array_map(fn($f) => ['target_id' => $f->id(), 'display' => 1, 'description' => count($file) > 1 ? $this->descrizioneFile($f->getFilename()) : mb_substr($titolo, 0, 255)], $file),
      'field_finanziamenti' => $finanziamento->id(),
      'field_tipologia_documento' => $this->tipologiaDocumento($documento['oggetto'], $termini['tipologia_documento']),
      'field_argomenti' => $termini['argomento'],
      'field_struttura_responsabile' => (int) $this->configFactory->get('gephyra_nuvola.settings')->get('finanziamenti_struttura') ?: NULL,
      'field_data_inizio' => $documento['data'] ? $this->dataCampo($documento['data']->format('d/m/Y')) : NULL,
      'field_protocollo' => $documento['protocollo'] !== '' ? mb_substr($documento['protocollo'], 0, 255) : NULL,
      'field_anno_scolastico' => $anno,
      'field_cig' => $cig,
    ]);
    $nodo->setRevisionLogMessage('Importato da Nuvola (documento ' . $documento['guid'] . ').');
    $nodo->save();
    return $nodo;
  }

  /**
   * Il termine della tipologia di un Documento, dalle parole dell'oggetto.
   */
  protected function tipologiaDocumento(string $oggetto, int $ripiego): int {
    foreach (self::TIPOLOGIE_DOCUMENTO as $regola => $nome) {
      // Se il termine non c'è sul sito si passa alla regola dopo: senza
      // «Determine negoziali» le determine vanno in «Bandi e gare».
      if (preg_match($regola, $oggetto) && ($tid = $this->termine('tipologia_documenti', $nome))) {
        return $tid;
      }
    }
    return $ripiego;
  }

  /**
   * Una data «d/m/Y» come la vuole un campo data e ora: mezzanotte UTC.
   *
   * Non la mezzanotte italiana: salvata in UTC sarebbe le 22 (o le 23) del
   * giorno prima, e chi guarda con un fuso diverso da Roma vedrebbe un giorno
   * in meno. A mezzanotte UTC il giorno è lo stesso con ogni fuso europeo.
   */
  protected function dataCampo(string $giorno): string {
    return \DateTimeImmutable::createFromFormat('!d/m/Y', $giorno, new \DateTimeZone('UTC'))->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT);
  }

  /**
   * Il Finanziamento nuovo, in bozza, con i dati trovati.
   */
  protected function nuovoFinanziamento(array $riga, string $titolo, array $termini, int $autore, int $numero): NodeInterface {
    // Come circolari e notizie: solo l'iniziale maiuscola.
    $titolo = $this->maiuscolaIniziale($titolo);
    $config = $this->configFactory->get('gephyra_nuvola.settings');
    $tipologia = $this->termine('tipologia_finanziamenti', $riga['tipologia']) ?? $termini['tipologia'];
    $inizio = $riga['inizio'] !== '' ? $this->dataCampo($riga['inizio']) : NULL;
    // Creato e modificato alla data del primo documento, come i suoi
    // Documenti: non alla data dell'importazione.
    $quando = $riga['inizio'] !== '' ? \DateTimeImmutable::createFromFormat('!d/m/Y', $riga['inizio'], new \DateTimeZone('UTC'))->getTimestamp() : \Drupal::time()->getRequestTime();
    $nodo = $this->entityTypeManager->getStorage('node')->create([
      'type' => 'finanziamento',
      'title' => mb_substr($titolo, 0, 255),
      'uid' => $autore,
      'status' => 0,
      'created' => $quando,
      'changed' => $quando,
      'field_abstract' => $titolo,
      'body' => [
        'value' => '<p>' . Html::escape((string) $config->get('finanziamenti_testo')) . '</p>',
        'format' => filter_default_format($this->entityTypeManager->getStorage('user')->load($autore)),
      ],
      'field_codice_cup' => $riga['cup'] !== '' ? $riga['cup'] : NULL,
      'field_codice_identificativo' => $riga['codice'] !== '' ? $riga['codice'] : NULL,
      'field_importo_finanziamento' => $riga['importo'] !== '' ? str_replace(['.', ','], ['', '.'], $riga['importo']) : NULL,
      'field_data_inizio' => $inizio,
      'field_persona_responsabile' => (int) $config->get('finanziamenti_persona') ?: NULL,
      'field_struttura_responsabile' => (int) $config->get('finanziamenti_struttura') ?: NULL,
      'field_stato_progetto' => $termini['stato'],
      'field_tipologia_finanziamento' => $tipologia,
      'field_argomenti' => $termini['argomento'],
    ]);
    $nodo->setRevisionLogMessage('Creato da Nuvola (bacheca ' . $numero . '): CUP, codice e importo letti dai PDF, da controllare.');
    foreach (['cup' => 'CUP', 'importo' => 'importo'] as $chiave => $nome) {
      if ($riga[$chiave] === '') {
        $this->logger->warning('Finanziamento da Nuvola «@titolo» (bacheca @n): @campo non trovato nei PDF, da compilare a mano.', ['@titolo' => $titolo, '@n' => $numero, '@campo' => $nome]);
      }
    }
    return $nodo;
  }

  /**
   * Mette nella riga i dati trovati nei PDF e quelli ricavati dalla bacheca.
   */
  protected function datiInRiga(RaccoltaDati $dati, array $documenti, string $titolo, array $riga): array {
    $riga['cup'] = $dati->cup() ?? '';
    $riga['codice'] = $dati->codice() ?? '';
    $importo = $dati->importo();
    $riga['importo'] = $importo === NULL ? '' : number_format($importo, 2, ',', '.');
    $date = array_filter(array_column($documenti, 'data'));
    $riga['inizio'] = $date ? min($date)->format('d/m/Y') : '';
    $riga['tipologia'] = '';
    foreach (self::TIPOLOGIE as $regola => $nome) {
      if (preg_match($regola, $titolo . ' ' . $riga['codice'])) {
        $riga['tipologia'] = $nome;
        break;
      }
    }
    if ($riga['tipologia'] === '' || $this->termine('tipologia_finanziamenti', $riga['tipologia']) === NULL) {
      $riga['tipologia'] = (string) $this->configFactory->get('gephyra_nuvola.settings')->get('finanziamenti_tipologia');
    }
    return $riga;
  }

  /**
   * Un Finanziamento del sito con quel CUP, se c'è.
   */
  protected function finanziamentoConCup(string $cup): ?int {
    $ids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'finanziamento')
      ->condition('field_codice_cup', $cup)
      ->range(0, 1)
      ->execute();
    return $ids ? (int) reset($ids) : NULL;
  }

  /**
   * Stato, tipologie di ripiego e argomento dalle impostazioni.
   *
   * @return array<string, int>
   *   Id dei termini.
   *
   * @throws \Drupal\gephyra\Exception\GephyraException
   *   Se uno manca.
   */
  protected function terminiFinanziamento(): array {
    $config = $this->configFactory->get('gephyra_nuvola.settings');
    $termini = [];
    foreach (self::TERMINI_FINANZIAMENTO as $chiave => [$vocabolario, $impostazione]) {
      $nome = (string) $config->get($impostazione);
      $termini[$chiave] = $this->termine($vocabolario, $nome);
      if ($termini[$chiave] === NULL) {
        throw new GephyraException((string) $this->t('Nel vocabolario «@vocabolario» manca il termine «@nome» indicato nelle impostazioni di Nuvola.', ['@vocabolario' => $vocabolario, '@nome' => $nome]));
      }
    }
    return $termini;
  }

  /**
   * I termini delle impostazioni dei finanziamenti: chiave => [vocabolario, impostazione].
   */
  const TERMINI_FINANZIAMENTO = [
    'stato' => ['stato_progetti', 'finanziamenti_stato'],
    'tipologia' => ['tipologia_finanziamenti', 'finanziamenti_tipologia'],
    'argomento' => ['argomenti', 'finanziamenti_argomento'],
    'tipologia_documento' => ['tipologia_documenti', 'finanziamenti_tipologia_documento'],
  ];

  /**
   * I numeri di bacheca scritti nelle impostazioni: «7, 8\n15-22».
   *
   * @return int[]|null
   *   I numeri, in ordine e senza doppioni; NULL se il testo non è valido.
   */
  public static function numeriBacheche(string $testo): ?array {
    $numeri = [];
    foreach (preg_split('/[\s,;]+/', trim($testo), -1, PREG_SPLIT_NO_EMPTY) as $pezzo) {
      if (preg_match('/^(\d+)-(\d+)$/', $pezzo, $m) && (int) $m[1] <= (int) $m[2] && (int) $m[2] - (int) $m[1] < 500) {
        $numeri = array_merge($numeri, range((int) $m[1], (int) $m[2]));
      }
      elseif (preg_match('/^\d+$/', $pezzo)) {
        $numeri[] = (int) $pezzo;
      }
      else {
        return NULL;
      }
    }
    $numeri = array_values(array_unique(array_filter($numeri)));
    sort($numeri);
    return $numeri;
  }

  /**
   * I numeri di bacheca riscritti con gli intervalli: [7, 8, 9, 14] → «7-9, 14».
   */
  public static function testoBacheche(array $numeri): string {
    $numeri = array_values(array_unique(array_map('intval', $numeri)));
    sort($numeri);
    $pezzi = [];
    for ($i = 0; $i < count($numeri); $i = $j + 1) {
      for ($j = $i; $j + 1 < count($numeri) && $numeri[$j + 1] === $numeri[$j] + 1; $j++);
      $pezzi[] = $j > $i ? $numeri[$i] . '-' . $numeri[$j] : (string) $numeri[$i];
    }
    return implode(', ', $pezzi);
  }

  /**
   * Una riga del resoconto, vuota.
   */
  protected function riga(int $numero, string $esito, string $titolo = ''): array {
    return [
      'bacheca' => (string) $numero,
      'titolo' => $this->maiuscolaIniziale($titolo),
      'nid' => '',
      'cup' => '',
      'codice' => '',
      'importo' => '',
      'inizio' => '',
      'tipologia' => '',
      'documenti' => '',
      'esito' => $esito,
    ];
  }

}
