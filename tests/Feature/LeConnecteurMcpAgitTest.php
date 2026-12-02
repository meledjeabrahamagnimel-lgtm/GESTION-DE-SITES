<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SchemaDisponible;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Modules\Noyau\Entreprises\Modeles\Entreprise;
use Modules\Noyau\Entreprises\Modeles\HabilitationAction;
use Modules\Noyau\Entreprises\Modeles\Site;
use Modules\Noyau\Entreprises\Modeles\Ville;
use Modules\Noyau\Entreprises\Services\ProvisionneurEntreprise;
use Modules\Noyau\Entreprises\Support\HabilitationsDActions;
use Modules\Noyau\Exploitation\Modeles\ObjectifEntreprise;
use Modules\Noyau\IA\Modeles\ActionIA;
use Modules\Noyau\IA\Modeles\PropositionEcritureIA;
use Modules\Noyau\Mcp\Support\ConnecteurMcp;
use Modules\Noyau\Mcp\Support\GestesParMcp;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Le connecteur MCP agit — 01/12.
 *
 * « Pourquoi en lecture seule ? Le but était l'accès total : modification, édition, suppression. »
 * Les gestes du module Assistant et des propositions d'écritures deviennent des outils MCP, pour qui
 * a `mcp.ecrire` et l'habilitation du geste ; ce qui efface ou réécrit passe en deux temps (aperçu,
 * jeton de confirmation à usage unique et court).
 *
 * Le décor (le 25/11/2026) : Alpha, connecteur ouvert ; son gérant a `mcp.utiliser` (accordé à son
 * compte) ; un objectif « Objectif 2026 » à deux tranches (Bronze 100 000 000, Or 150 000 000) ; une
 * proposition d'écriture en attente. Bêta a son propre objectif, qu'Alpha ne doit jamais toucher.
 */
class LeConnecteurMcpAgitTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $alpha;

    private User $gerant;

    private ObjectifEntreprise $objectif;

    private ObjectifEntreprise $objectifBeta;

    private string $clair;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-25 10:00:00');
        SchemaDisponible::oublier();
        HabilitationsDActions::oublier();

        $this->alpha = Entreprise::create(['nom' => 'Alpha', 'slug' => 'alpha', 'est_active' => true]);
        $beta = Entreprise::create(['nom' => 'Bêta', 'slug' => 'beta', 'est_active' => true]);
        $this->alpha->forceFill(['connecteur_mcp_actif' => true])->save();
        ProvisionneurEntreprise::creerRoles($this->alpha);

        $abidjan = Ville::create(['entreprise_id' => $this->alpha->id, 'code' => 'ABJ', 'nom' => 'Abidjan', 'est_actif' => true]);
        $abj = Site::create(['entreprise_id' => $this->alpha->id, 'ville_id' => $abidjan->id, 'code' => 'A1', 'nom' => 'Abidjan Zone 4', 'est_actif' => true]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->alpha->id);
        $this->gerant = User::create([
            'entreprise_id' => $this->alpha->id, 'name' => 'Gérant Alpha', 'email' => 'gerant@alpha.test', 'password' => Hash::make('motdepasse123'),
            'ville_id' => $abidjan->id, 'site_id' => $abj->id, 'est_actif' => true, 'doit_changer_mot_de_passe' => false,
        ]);
        $this->gerant->assignRole('gerant');
        $this->gerant = $this->gerant->fresh();
        $this->accorder('utiliser');

        $this->objectif = ObjectifEntreprise::withoutGlobalScopes()->create(['entreprise_id' => $this->alpha->id, 'libelle' => 'Objectif 2026',
            'date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'ville_id' => null, 'activite' => null]);
        $this->objectif->tranches()->create(['rang' => 1, 'libelle' => 'Bronze', 'montant' => 100000000]);
        $this->objectif->tranches()->create(['rang' => 2, 'libelle' => 'Or', 'montant' => 150000000]);

        $this->objectifBeta = ObjectifEntreprise::withoutGlobalScopes()->create(['entreprise_id' => $beta->id, 'libelle' => 'Objectif Bêta',
            'date_debut' => '2026-01-01', 'date_fin' => '2026-12-31', 'ville_id' => null, 'activite' => null]);
        $this->objectifBeta->tranches()->create(['rang' => 1, 'libelle' => 'Seul', 'montant' => 5000]);

        [, $this->clair] = ConnecteurMcp::generer($this->gerant, 'Portable', 90);
        Auth::forgetGuards();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tranches(): array
    {
        return ['objectif_id' => $this->objectif->id, 'tranches' => [['libelle' => 'Bronze', 'montant' => '120000000'], ['libelle' => 'Or', 'montant' => '175000000.5']]];
    }

    private function bronze(): int|float
    {
        return montant_de($this->objectif->tranches()->where('rang', 1)->value('montant'));
    }

    public function test_sans_mcp_ecrire_les_outils_d_ecriture_n_apparaissent_pas_et_sont_refuses(): void
    {
        $noms = collect($this->appeler('tools/list')->assertOk()->json('result.tools'))->pluck('name')->all();

        foreach (['modifier_objectif', 'supprimer_piece_importee', 'corriger_client', 'enregistrer_tva_lue', 'relier_prospection_devis',
            'proposer_ecritures', 'confirmer_ecriture_proposee', 'rejeter_ecriture_proposee', 'lire_pour_agir'] as $outil) {
            $this->assertNotContains($outil, $noms, $outil.' sans mcp.ecrire.');
        }

        $this->assertNotNull($this->appeler('tools/call', ['name' => 'modifier_objectif', 'arguments' => $this->tranches()])->json('error'));
        $this->assertSame(100000000, $this->bronze(), 'Rien n\'a changé.');
        $this->assertSame([], $this->outil('perimetre')['gestes_ouverts']);

        // Même par le service, sans passer par la liste : refusé.
        $this->actingAs($this->gerant);
        $this->assertFalse(GestesParMcp::peutEcrire($this->gerant));
    }

    public function test_avec_mcp_ecrire_les_gestes_apparaissent_selon_l_habilitation_de_chacun(): void
    {
        $this->accorder('ecrire');
        $outils = collect($this->appeler('tools/list')->assertOk()->json('result.tools'))->keyBy('name');

        // Le gérant a, à l'écran : les objectifs, la suppression d'une pièce, la fusion des clients, la TVA lue, les écritures.
        foreach (['modifier_objectif', 'supprimer_piece_importee', 'corriger_client', 'enregistrer_tva_lue', 'confirmer_ecriture_proposee', 'rejeter_ecriture_proposee', 'lire_pour_agir'] as $outil) {
            $this->assertTrue($outils->has($outil), $outil.' pour le gérant habilité.');
        }

        $this->assertTrue($outils['modifier_objectif']['annotations']['destructiveHint']);
        $this->assertFalse($outils['modifier_objectif']['annotations']['readOnlyHint']);
        $this->assertArrayHasKey('confirmation', $outils['modifier_objectif']['inputSchema']['properties']);
        $this->assertArrayHasKey('tranches', $outils['modifier_objectif']['inputSchema']['properties'], 'Le schéma est celui du geste de l\'Assistant.');
        $this->assertFalse($outils['rejeter_ecriture_proposee']['annotations']['destructiveHint'], 'Écarter une proposition se fait en un temps.');

        // Retirer l'habilitation de l'écran retire l'outil, même avec mcp.ecrire.
        HabilitationAction::query()->create(['domaine' => 'comptabilite', 'action' => 'lire_tva', 'role' => null, 'user_id' => $this->gerant->id, 'accorde' => false]);
        $noms = collect($this->appeler('tools/list')->json('result.tools'))->pluck('name')->all();
        $this->assertNotContains('enregistrer_tva_lue', $noms);
        $this->assertNotNull($this->appeler('tools/call', ['name' => 'enregistrer_tva_lue', 'arguments' => ['facture_id' => 1, 'ht' => '1', 'tva' => '0']])->json('error'));
    }

    public function test_un_geste_destructif_s_execute_en_deux_temps_et_laisse_sa_trace(): void
    {
        $this->accorder('ecrire');

        $lu = $this->outil('lire_pour_agir', ['quoi' => 'objectifs']);
        $this->assertSame([$this->objectif->id], array_column($lu, 'id'), 'Les objectifs d\'Alpha seulement.');

        // Premier temps : l'aperçu, rien n'est écrit.
        $apercu = $this->outil('modifier_objectif', $this->tranches());
        $this->assertStringStartsWith('apercu', $apercu['etat']);
        $this->assertStringStartsWith(GestesParMcp::PREFIXE, $apercu['confirmation']);
        $this->assertSame('100 000 000 F', explode(' : ', $apercu['avant_apres'][0]['avant'])[1]);
        $this->assertSame('120 000 000 F', explode(' : ', $apercu['avant_apres'][0]['apres'])[1]);
        $this->assertSame(100000000, $this->bronze(), 'Rien ne change à l\'aperçu.');

        // Le jeton n'est gardé qu'en empreinte.
        $this->assertSame(0, ActionIA::query()->where('jeton_empreinte', $apercu['confirmation'])->count());
        $this->assertSame(1, ActionIA::query()->where('jeton_empreinte', hash('sha256', $apercu['confirmation']))->count());

        // Second temps : le jeton, et seulement lui. D'autres paramètres glissés ne remplacent pas ceux de l'aperçu.
        $fait = $this->outil('modifier_objectif', ['confirmation' => $apercu['confirmation'], 'objectif_id' => $this->objectifBeta->id,
            'tranches' => [['libelle' => 'X', 'montant' => '1']]]);
        $this->assertSame('execute', $fait['etat']);
        $this->assertSame(120000000, $this->bronze());
        $this->assertSame(175000000.5, montant_de($this->objectif->tranches()->where('rang', 2)->value('montant')), 'Sans arrondi.');
        $this->assertEquals(5000, $this->objectifBeta->tranches()->value('montant'), 'L\'objectif de Bêta n\'a pas bougé.');

        $action = ActionIA::query()->where('module', 'mcp')->sole();
        $this->assertSame('executee', $action->statut);
        $this->assertSame('jeton « Portable »', $action->client_mcp);
        $this->assertTrue(DB::table('activity_log')->where('description', 'like', '%par MCP (jeton « Portable »), compte Gérant Alpha')->exists());
    }

    public function test_un_jeton_reutilise_expire_ou_d_un_autre_geste_est_refuse(): void
    {
        $this->accorder('ecrire');

        $premier = $this->outil('modifier_objectif', $this->tranches())['confirmation'];
        $this->outil('modifier_objectif', ['confirmation' => $premier]);

        // Réutilisé : refusé, rien de plus n'est écrit.
        $refus = $this->appeler('tools/call', ['name' => 'modifier_objectif', 'arguments' => ['confirmation' => $premier]]);
        $this->assertTrue($refus->json('result.isError'));
        $this->assertStringContainsString('déjà servi', $refus->json('result.content.0.text'));
        $this->assertSame(1, ActionIA::query()->where('statut', 'executee')->count());

        // Expiré : refusé, l'objectif garde ses valeurs.
        $second = $this->outil('modifier_objectif', ['objectif_id' => $this->objectif->id, 'tranches' => [['libelle' => 'Bronze', 'montant' => '130000000'], ['libelle' => 'Or', 'montant' => '180000000']]])['confirmation'];
        Carbon::setTestNow(now()->addMinutes(GestesParMcp::MINUTES + 1));
        $refus = $this->appeler('tools/call', ['name' => 'modifier_objectif', 'arguments' => ['confirmation' => $second]]);
        $this->assertTrue($refus->json('result.isError'));
        $this->assertStringContainsString('expiré', $refus->json('result.content.0.text'));
        $this->assertSame(120000000, $this->bronze());

        // Inventé, ou pris pour un autre geste : refusé.
        $troisieme = $this->outil('modifier_objectif', $this->tranches())['confirmation'];
        $autre = $this->appeler('tools/call', ['name' => 'supprimer_piece_importee', 'arguments' => ['confirmation' => $troisieme]]);
        $this->assertTrue($autre->json('result.isError'));
        $this->assertTrue($this->appeler('tools/call', ['name' => 'modifier_objectif', 'arguments' => ['confirmation' => 'gds_ok_invente']])->json('result.isError'));
    }

    public function test_un_jeton_ne_sert_qu_a_son_compte(): void
    {
        $this->accorder('ecrire');
        $jeton = $this->outil('modifier_objectif', $this->tranches())['confirmation'];

        // Un second gérant d'Alpha, habilité lui aussi, ne peut pas confirmer l'aperçu du premier.
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->alpha->id);
        $autre = User::create(['entreprise_id' => $this->alpha->id, 'name' => 'Second', 'email' => 'second@alpha.test', 'password' => Hash::make('motdepasse123'),
            'est_actif' => true, 'doit_changer_mot_de_passe' => false]);
        $autre->assignRole('gerant');
        foreach (['utiliser', 'ecrire'] as $action) {
            HabilitationAction::query()->create(['domaine' => 'mcp', 'action' => $action, 'role' => null, 'user_id' => $autre->id, 'accorde' => true]);
        }
        [, $clairAutre] = ConnecteurMcp::generer($autre->fresh(), 'Autre', 90);

        $refus = $this->appeler('tools/call', ['name' => 'modifier_objectif', 'arguments' => ['confirmation' => $jeton]], $clairAutre);
        $this->assertTrue($refus->json('result.isError'));
        $this->assertSame(100000000, $this->bronze());
    }

    public function test_les_verrous_de_l_ecran_tiennent_a_l_apercu(): void
    {
        $this->accorder('ecrire');

        // Tranches décroissantes : refusées comme à l'écran, aucun jeton donné.
        $refus = $this->appeler('tools/call', ['name' => 'modifier_objectif', 'arguments' => ['objectif_id' => $this->objectif->id,
            'tranches' => [['libelle' => 'A', 'montant' => '200'], ['libelle' => 'B', 'montant' => '100']]]]);
        $this->assertTrue($refus->json('result.isError'));
        $this->assertStringContainsString('croissant', $refus->json('result.content.0.text'));

        // L'objectif d'une autre entreprise n'existe pas pour ce compte.
        $refus = $this->appeler('tools/call', ['name' => 'modifier_objectif', 'arguments' => ['objectif_id' => $this->objectifBeta->id, 'tranches' => [['libelle' => 'A', 'montant' => '1']]]]);
        $this->assertTrue($refus->json('result.isError'));
        $this->assertSame(0, ActionIA::query()->count());
    }

    public function test_un_geste_sans_effacement_s_execute_en_un_temps(): void
    {
        $this->accorder('ecrire');
        $proposition = PropositionEcritureIA::query()->create([
            'entreprise_id' => $this->alpha->id, 'user_id' => $this->gerant->id, 'lot' => 'l1', 'module' => 'ecritures', 'date_operation' => '2026-11-20',
            'code_journal' => 'OD', 'libelle' => 'Essai', 'lignes' => [], 'total' => '1000', 'statut' => PropositionEcritureIA::PROPOSEE,
        ]);

        $this->assertSame([$proposition->id], array_column($this->outil('lire_pour_agir', ['quoi' => 'ecritures_proposees']), 'proposition_id'));

        $fait = $this->outil('rejeter_ecriture_proposee', ['proposition_id' => $proposition->id]);
        $this->assertSame('execute', $fait['etat']);
        $this->assertSame(PropositionEcritureIA::REJETEE, $proposition->fresh()->statut);
        $this->assertTrue(DB::table('activity_log')->where('description', 'like', 'MCP : Rejeter le groupe proposé%par MCP (jeton « Portable »)%')->exists());
    }

    public function test_le_super_admin_accorde_mcp_ecrire(): void
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId(0);
        Role::findOrCreate('super_admin', 'web');
        $admin = User::create(['name' => 'Fondateur', 'email' => 'fondateur@plateforme.test', 'password' => Hash::make('mot-de-passe-de-test'),
            'est_actif' => true, 'est_fondateur' => true]);
        $admin->assignRole('super_admin');

        $this->actingAs($admin)->get(route('super-admin.ia.configuration', ['entreprise' => $this->alpha->id]))->assertOk()
            ->assertSee('value="mcp.utiliser"', false)->assertSee('value="mcp.ecrire"', false);

        $this->actingAs($admin)->post(route('super-admin.ia.habiliter'), [
            'entreprise_id' => $this->alpha->id, 'beneficiaire' => 'compte', 'compte' => $this->gerant->id,
            'gestes' => ['mcp.ecrire'], 'sens' => 'accorder', 'section' => 'mcp',
        ])->assertRedirect()->assertSessionHasNoErrors();

        HabilitationsDActions::oublier();
        Auth::forgetGuards();
        $this->assertContains('modifier_objectif', collect($this->appeler('tools/list')->json('result.tools'))->pluck('name')->all());
    }

    // ───────────────────────────────────────────────────────────── outillage

    private function accorder(string $action): void
    {
        HabilitationAction::query()->create(['domaine' => 'mcp', 'action' => $action, 'role' => null, 'user_id' => $this->gerant->id, 'accorde' => true]);
        HabilitationsDActions::oublier();
    }

    private function appeler(string $methode, array $params = [], ?string $jeton = null): TestResponse
    {
        Auth::forgetGuards();
        HabilitationsDActions::oublier();

        return $this->withHeaders(['Authorization' => 'Bearer '.($jeton ?? $this->clair), 'Accept' => 'application/json, text/event-stream'])
            ->postJson('/mcp/gestion', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $methode] + ($params !== [] ? ['params' => $params] : []));
    }

    /** @return array<string, mixed> */
    private function outil(string $nom, array $arguments = []): array
    {
        $reponse = $this->appeler('tools/call', ['name' => $nom, 'arguments' => (object) $arguments])->assertOk();
        $this->assertFalse((bool) $reponse->json('result.isError'), $nom.' : '.$reponse->json('result.content.0.text'));

        return json_decode($reponse->json('result.content.0.text'), true, flags: JSON_THROW_ON_ERROR);
    }
}
