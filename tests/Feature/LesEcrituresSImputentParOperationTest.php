<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Livewire\Volt\Volt;
use Modules\Noyau\Comptabilite\Jobs\GenererEtDeverser;
use Modules\Noyau\Comptabilite\Modeles\OperationComptable;
use Modules\Noyau\Comptabilite\Services\GenerateurDEcritures;
use Modules\Noyau\Comptabilite\Services\LancementsComptables;
use Modules\Noyau\Comptabilite\Services\LettrageComptable;
use Modules\Noyau\Comptabilite\Services\PropositionsDEcrituresIA;
use Modules\Noyau\Comptabilite\Services\ValidationDesOperations;
use Modules\Noyau\Entreprises\Modeles\Entreprise;
use Modules\Noyau\Entreprises\Modeles\Ville;
use Modules\Noyau\IA\Agents\AgentComptable;
use Modules\Noyau\IA\Modeles\ActionIA;
use Modules\Noyau\IA\Modeles\PropositionEcritureIA;
use Modules\Noyau\IA\Services\ActionsConfirmables;
use Modules\Noyau\IA\Services\RefusDAction;
use Tests\PrepareLesAssistants;
use Tests\TestCase;

/**
 * Les écritures s'imputent opération par opération — 01/12.
 *
 * « Déverser » dit la vérité ; « Générer » propose et une personne valide ; une seule source fait
 * foi (la règle ou l'IA) ; les FNE d'abord et la sortie qui paie une pièce déjà portée devient un
 * règlement ; l'IA change un compte ou propose un lettrage, rien sans confirmation.
 */
class LesEcrituresSImputentParOperationTest extends TestCase
{
    use PrepareLesAssistants;
    use RefreshDatabase;

    private Entreprise $e;

    private Ville $ville;

    private User $gerant;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->e, $this->ville, $site] = $this->entreprise('Alpha');
        $this->gerant = $this->compte($this->e, 'gerant', 'gerant@alpha.test', $this->ville, $site);
        $this->actingAs($this->gerant);
    }

    // ── Déverser dit la vérité ─────────────────────────────────────────────────────────────

    public function test_deverser_sans_liaison_le_dit_et_ne_lance_rien(): void
    {
        Bus::fake();
        $this->sortie('CARBURANT ATELIER', 15000);
        $this->generer();

        Volt::test('comptabilite.ecritures')->call('deverser')
            ->assertSet('avis', LancementsComptables::SANS_LIAISON)
            ->assertSee('Aucune liaison COMPTAFLOW active')->assertDontSee('Déversement lancé');
        Bus::assertNotDispatched(GenererEtDeverser::class);
    }

    public function test_deverser_sans_ecriture_validee_le_dit_et_ne_lance_rien(): void
    {
        Bus::fake();
        $this->lier();
        $this->sortie('CARBURANT ATELIER', 15000);
        $this->generer();   // proposée, pas validée : rien n'est prêt à partir

        Volt::test('comptabilite.ecritures')->call('deverser')
            ->assertSet('avis', LancementsComptables::RIEN_A_ENVOYER)->assertSee('Aucune écriture prête à envoyer');
        Bus::assertNotDispatched(GenererEtDeverser::class);
    }

    public function test_deverser_lance_puis_montre_le_bilan_reel_avec_les_motifs(): void
    {
        Sleep::fake();
        $this->lier();
        $this->sortie('CARBURANT ATELIER', 15000);
        $this->sortie('LOYER BUREAU', 20000);
        $this->generer();
        foreach (OperationComptable::withoutGlobalScopes()->pluck('id') as $id) {
            ValidationDesOperations::valider($this->gerant, $id);
        }
        $n = 0;
        Http::fake(function ($r) use (&$n) {
            if (str_ends_with($r->url(), '/referentiel/deverser')) {
                return Http::response(['success' => true]);
            }

            return ++$n === 1 ? Http::response(['success' => true, 'refus' => []])
                : Http::response(['success' => false, 'refus' => ['compte 605000 inconnu']], 422);
        });

        // La file est synchrone en épreuve : le travail est fini au retour du clic.
        Volt::test('comptabilite.ecritures')->call('deverser')
            ->assertSee('1 acceptée(s), 1 refusée(s) par COMPTAFLOW')->assertSee('compte 605000 inconnu');
        $this->assertNull(LancementsComptables::enCours($this->e->id), 'la marque « en cours » est retirée');
    }

    // ── Proposer, choisir le compte, valider ──────────────────────────────────────────────

    public function test_un_compte_change_puis_valide_entre_au_journal_sans_toucher_un_montant(): void
    {
        $this->sortie('CARBURANT ATELIER', 15000.25);
        $this->generer();
        $op = OperationComptable::withoutGlobalScopes()->sole();
        $this->assertSame('autres', $op->rubrique);

        // Proposée : pas au journal.
        Volt::test('comptabilite.ecritures')->set('annee', 2026)->set('statut', 'prete')->assertDontSee('618000');

        $page = Volt::test('comptabilite.ecritures-imputation')->set('annee', 2026)->set('onglet', 'autres')
            ->assertSee('Proposée par la règle, à valider')->assertSee('618000');
        $page->call('changerLeCompte', $op->id, 1, '999999')->assertSee('n\'est pas au plan');
        $page->call('changerLeCompte', $op->id, 1, '605000')->assertSee('proposé 618000, choisi 605000');
        $this->assertSame(['605000', '571101'], $op->fresh()->lignes->pluck('compte')->all());
        $this->assertSame('15000.25', rtrim(rtrim((string) $op->fresh()->lignes[0]->debit, '0'), '.'), 'le montant ne bouge pas');

        // Une régénération sans changement de la source garde le choix.
        $this->generer();
        $this->assertSame('605000', OperationComptable::withoutGlobalScopes()->sole()->lignes[0]->compte);

        $page->call('valider', $op->id);
        $this->assertNotNull($op->fresh()->validee_le);
        Volt::test('comptabilite.ecritures')->set('annee', 2026)->set('statut', 'prete')->assertSee('605000');

        // Validée : ses comptes ne se changent plus, et elle ne se valide pas deux fois.
        $page->call('changerLeCompte', $op->id, 1, '618000')->assertSee('est validée');
        $this->expectException(RefusDAction::class);
        ValidationDesOperations::valider($this->gerant, $op->id);
    }

    public function test_une_ligne_de_tiers_reste_sur_son_collectif_et_le_voisin_n_existe_pas(): void
    {
        $this->sortie('ACHAT PIECES FILTRE', 40000, 'CFAO');
        $this->generer();
        $op = OperationComptable::withoutGlobalScopes()->sole();

        try {
            ValidationDesOperations::changerLesComptes($this->gerant, $op->id, [1 => '411000']);
            $this->fail('le tiers fournisseur ne passe pas sur un autre compte');
        } catch (RefusDAction $e) {
            $this->assertStringContainsString('reste sur son compte collectif', $e->getMessage());
        }

        [$autre, $v, $s] = $this->entreprise('Beta');
        $voisin = $this->compte($autre, 'gerant', 'gerant@beta.test', $v, $s);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        ValidationDesOperations::valider($voisin, $op->id);
    }

    public function test_la_validation_groupee_ne_prend_que_la_page_et_le_caissier_n_imputte_pas(): void
    {
        $this->sortie('CARBURANT ATELIER', 15000);
        $this->sortie('PEAGE AUTOROUTE', 2000);
        $this->generer();

        Volt::test('comptabilite.ecritures-imputation')->set('annee', 2026)->set('onglet', 'autres')->call('validerLaPage');
        $this->assertSame(2, OperationComptable::withoutGlobalScopes()->whereNotNull('validee_le')->count());

        $caissier = $this->compte($this->e, 'caissier', 'caisse@alpha.test', $this->ville);
        $this->accorder($caissier, 'comptabilite', 'voir');
        Volt::actingAs($caissier)->test('comptabilite.ecritures-imputation')->call('valider', 1)->assertForbidden();
        Volt::actingAs($caissier)->test('comptabilite.ecritures-imputation')->call('changerLeCompte', 1, 1, '605000')->assertForbidden();
    }

    public function test_les_ventes_listent_chaque_facture_du_ca_meme_sans_proposition(): void
    {
        $f = DB::table('factures')->insertGetId([
            'entreprise_id' => $this->e->id, 'numero' => 'F-1', 'n_facture' => 'F087', 'date' => '2026-03-02',
            'client' => 'Allianz', 'activite' => 'Mécanique', 'montant' => 118000,
        ]);
        $page = Volt::test('comptabilite.ecritures-imputation')->set('annee', 2026)->set('onglet', 'ventes')
            ->assertSee('Facture F087')->assertSee('Pas encore d\'écritures proposées', false);

        $page->call('proposer', 'facture', $f)->assertSee('TVA à lire sur la facture');
        $op = OperationComptable::withoutGlobalScopes()->where('source', 'facture')->sole();
        $page->call('ouvrir', $op->id)->set('ht', '100000')->set('tva', '18000')->call('lireLaTva')->assertHasNoErrors();
        $vente = OperationComptable::withoutGlobalScopes()->where('source', 'facture')->sole();
        $this->assertSame(['411000', '706100', '443200'], $vente->lignes->pluck('compte')->all());
        $this->assertNull($vente->validee_le, 'la TVA lue repropose ; une personne valide encore');
    }

    // ── Une seule source fait foi ─────────────────────────────────────────────────────────

    public function test_une_piece_validee_par_la_regle_est_refusee_a_l_ia(): void
    {
        $this->accorder($this->gerant, 'comptabilite', 'imputer_ia');
        $sortie = $this->sortie('CARBURANT ATELIER', 15000);
        $this->generer();
        ValidationDesOperations::valider($this->gerant, OperationComptable::withoutGlobalScopes()->value('id'));

        $reponse = (new AgentComptable($this->gerant))->executer('proposer_ecritures', ['groupes' => [$this->groupeIA($sortie)]]);

        $this->assertStringContainsString('déjà validée par la règle', $reponse);
        $this->assertSame(0, PropositionEcritureIA::query()->count());
    }

    public function test_une_piece_ecrite_par_l_ia_se_tait_a_la_regle_et_refuse_sa_validation(): void
    {
        $this->accorder($this->gerant, 'comptabilite', 'imputer_ia');
        $sortie = $this->sortie('CARBURANT ATELIER', 15000);
        $this->generer();
        $brouillon = OperationComptable::withoutGlobalScopes()->where('source', 'caisse')->sole();

        (new AgentComptable($this->gerant))->executer('proposer_ecritures', ['groupes' => [$this->groupeIA($sortie)]]);
        $proposition = PropositionEcritureIA::query()->sole();
        $this->assertSame(['caisse', $sortie], [$proposition->source, (int) $proposition->source_id]);
        PropositionsDEcrituresIA::confirmer($this->gerant, $proposition->id);

        // L'IA fait foi : son opération est au journal, le brouillon de la règle a disparu…
        $ia = OperationComptable::withoutGlobalScopes()->where('source', 'ia')->sole();
        $this->assertNotNull($ia->validee_le);
        $this->assertNull(OperationComptable::withoutGlobalScopes()->find($brouillon->id));
        // … et la règle ne le repropose pas.
        $bilan = (new GenerateurDEcritures($this->e->id))->generer('2026-01-01', '2026-12-31');
        $this->assertSame(1, $bilan['tenues_par_ia']);
        $this->assertSame(0, OperationComptable::withoutGlobalScopes()->where('source', 'caisse')->count());

        // Une opération de la règle sur cette source ne se valide pas (verrou posé avant elle).
        $regle = OperationComptable::withoutGlobalScopes()->create([
            'entreprise_id' => $this->e->id, 'numero_saisie' => 99, 'nature' => 'ChargeCaisse', 'source' => 'caisse', 'source_id' => $sortie,
            'empreinte' => 'x', 'date_operation' => '2026-03-01', 'code_journal' => 'CA01', 'libelle' => 'doublon', 'total_debit' => 15000, 'total_credit' => 15000, 'statut' => 'prete',
        ]);
        DB::table('lignes_comptables')->insert([
            ['operation_id' => $regle->id, 'entreprise_id' => $this->e->id, 'rang' => 1, 'compte' => '618000', 'libelle' => 'x', 'debit' => 15000, 'credit' => 0],
            ['operation_id' => $regle->id, 'entreprise_id' => $this->e->id, 'rang' => 2, 'compte' => '571101', 'libelle' => 'x', 'debit' => 0, 'credit' => 15000],
        ]);
        $this->expectExceptionMessage('déjà écrite par l\'IA');
        ValidationDesOperations::valider($this->gerant, $regle->id);
    }

    // ── Les FNE d'abord, et jamais deux charges ───────────────────────────────────────────

    public function test_la_fne_passe_avant_la_caisse_et_la_sortie_qui_la_paie_est_un_reglement(): void
    {
        $fne = DB::table('factures_fne')->insertGetId([
            'entreprise_id' => $this->e->id, 'reference' => '2626A0000003', 'date_facture' => '2026-03-01', 'emetteur_nom' => 'CFAO', 'emetteur_ncc' => 'CI1',
            'montant_ht' => 50000, 'montant_tva' => 9000, 'timbre' => 0, 'montant_ttc' => 59000, 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Rangée « Fonctionnement » par son libellé : sans l'anti-doublon, elle ferait une seconde charge.
        $sortie = $this->sortie('FOURNITURE BUREAU', 59000, 'CFAO');
        $this->generer();

        $charge = OperationComptable::withoutGlobalScopes()->where('source', 'fne')->sole();
        $reglement = OperationComptable::withoutGlobalScopes()->where('source', 'caisse')->sole();
        $this->assertLessThan($reglement->numero_saisie, $charge->numero_saisie, 'la FNE est imputée d\'abord');
        $this->assertSame('ReglementAchat', $reglement->nature);
        $this->assertSame(['401000', '571101'], $reglement->lignes->pluck('compte')->all());
        $this->assertSame(1, OperationComptable::withoutGlobalScopes()->whereHas('lignes', fn ($q) => $q->where('compte', 'like', '6%'))->count(), 'une seule charge');

        Volt::test('comptabilite.ecritures-imputation')->set('annee', 2026)
            ->assertSet('onglet', 'fne')->assertSee('FNE n° 2626A0000003')
            ->set('onglet', 'fonctionnement')->assertSee('Déjà portée par la FNE n° 2626A0000003');
        $this->assertNotNull($fne);
        $this->assertNotNull($sortie);
    }

    // ── L'IA change un compte, propose un lettrage : rien sans confirmation ───────────────

    public function test_l_ia_change_un_compte_seulement_apres_confirmation(): void
    {
        $this->accorder($this->gerant, 'comptabilite', 'imputer_ia');
        $this->sortie('CARBURANT ATELIER', 15000);
        $this->generer();
        $op = OperationComptable::withoutGlobalScopes()->sole();
        $agent = new AgentComptable($this->gerant);
        $this->assertContains('modifier_comptes_ecriture', array_column($agent->outils(), 'name'));
        $this->assertStringContainsString('"id":'.$op->id, $agent->executer('operations_a_valider', []));

        $reponse = $agent->executer('modifier_comptes_ecriture', ['operation_id' => $op->id, 'changements' => [['rang' => 1, 'compte' => '605000']]]);
        $this->assertStringContainsString('PAS exécutée', $reponse);
        $this->assertSame('618000', $op->fresh()->lignes[0]->compte, 'une proposition ne change rien');
        $this->assertStringContainsString('Refusé', $agent->executer('modifier_comptes_ecriture', ['operation_id' => $op->id, 'changements' => [['rang' => 1, 'compte' => '123']]]));

        ActionsConfirmables::confirmer($this->gerant, ActionIA::query()->where('statut', 'proposee')->sole()->id);
        $this->assertSame('605000', $op->fresh()->lignes[0]->compte);
        $this->assertSame('618000', $op->fresh()->lignes[0]->compte_propose);
        $this->assertNull($op->fresh()->validee_le, 'changer n\'est pas valider');
    }

    public function test_un_lettrage_propose_par_l_ia_se_pose_a_la_confirmation_et_equilibre(): void
    {
        $this->accorder($this->gerant, 'comptabilite', 'imputer_ia');
        $piece = DB::table('factures_fournisseurs')->insertGetId([
            'entreprise_id' => $this->e->id, 'ville_id' => $this->ville->id, 'fournisseur' => 'CFAO', 'numero_piece' => 'FA-1',
            'date_facture' => '2026-03-01', 'montant' => 59000, 'montant_ht' => 50000, 'tva' => 9000,
        ]);
        $this->sortie('ACHAT PIECES', 59000, 'CFAO');
        $this->sortie('ACHAT PIECES', 1000, 'CFAO');
        $this->generer();
        foreach (OperationComptable::withoutGlobalScopes()->pluck('id') as $id) {
            ValidationDesOperations::valider($this->gerant, $id);
        }

        $propositions = LettrageComptable::propositions($this->e->id);
        $this->assertCount(1, $propositions, 'même tiers, même montant');
        $ids = [$propositions[0]['debit'], $propositions[0]['credit']];

        $agent = new AgentComptable($this->gerant);
        $this->assertStringContainsString('rapprochements_evidents', $agent->executer('lignes_a_lettrer', []));
        $ouvertes = LettrageComptable::ouvertes($this->e->id)->pluck('l.id')->all();
        $this->assertStringContainsString('Refusé : un lettrage équilibre', $agent->executer('proposer_lettrage', ['ligne_ids' => $ouvertes]));
        $agent->executer('proposer_lettrage', ['ligne_ids' => $ids]);
        $this->assertSame(0, DB::table('lettrages_comptables')->count(), 'rien avant confirmation');

        ActionsConfirmables::confirmer($this->gerant, ActionIA::query()->where('statut', 'proposee')->sole()->id);
        $lettrage = DB::table('lettrages_comptables')->sole();
        $this->assertSame(['A', '401000', 1], [$lettrage->code, $lettrage->compte, (int) $lettrage->par_ia]);
        $this->assertSame(2, DB::table('lignes_comptables')->where('lettrage_id', $lettrage->id)->count());

        // L'écran Lettrage le montre et le défait.
        Volt::test('comptabilite.ecritures-lettrage')->assertSee('Derniers lettrages')->call('delettrer', $lettrage->id);
        $this->assertSame(0, DB::table('lignes_comptables')->whereNotNull('lettrage_id')->count());
        $this->assertNotNull($piece);
    }

    // ── outils ─────────────────────────────────────────────────────────────────────────────

    private function groupeIA(int $sortie): array
    {
        return ['date' => '2026-03-01', 'journal' => 'CA01', 'libelle' => 'Carburant atelier', 'source' => 'caisse', 'source_id' => $sortie,
            'lignes' => [['compte' => '605000', 'debit' => '15000', 'credit' => '0'], ['compte' => '571101', 'debit' => '0', 'credit' => '15000']]];
    }

    private function lier(): void
    {
        config(['services.comptaflow.url' => 'https://comptaflow.test', 'services.comptaflow.secret' => 's']);
        DB::table('liaisons_comptaflow')->insert([
            'entreprise_id' => $this->e->id, 'comptaflow_company_id' => 7, 'cle_chiffree' => Crypt::encryptString('cle'), 'statut' => 'active',
        ]);
    }

    private function sortie(string $libelle, $montant, ?string $beneficiaire = null): int
    {
        return DB::table('mouvements_caisse')->insertGetId([
            'entreprise_id' => $this->e->id, 'ville_id' => $this->ville->id, 'date' => '2026-03-01', 'sens' => 'sortie',
            'libelle' => $libelle, 'montant' => $montant, 'beneficiaire' => $beneficiaire,
        ]);
    }

    private function generer(): void
    {
        (new GenerateurDEcritures($this->e->id))->generer('2026-01-01', '2026-12-31');
    }
}
