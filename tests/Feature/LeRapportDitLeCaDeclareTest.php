<?php

namespace Tests\Feature;

use App\Models\User;
use App\Support\SchemaDisponible;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Livewire\Volt\Volt;
use Modules\Noyau\Entreprises\Modeles\Entreprise;
use Modules\Noyau\Entreprises\Modeles\HabilitationAction;
use Modules\Noyau\Entreprises\Modeles\Site;
use Modules\Noyau\Entreprises\Modeles\Ville;
use Modules\Noyau\Entreprises\Services\ProvisionneurEntreprise;
use Modules\Noyau\Entreprises\Support\HabilitationsDActions;
use Modules\Noyau\Exploitation\Modeles\Facture;
use Modules\Noyau\IA\Outils\OutilsDeLecture;
use Modules\Noyau\Rapport\Modeles\PieceRapport;
use Modules\Noyau\Rapport\Services\RapportFinancier;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * L'onglet « Conformité » du rapport : le CA déclaré et le CA non déclaré — 01/12.
 *
 * Une vente est déclarée quand elle porte un n° de sticker de facture normalisée
 * (`RapportFinancier::estDeclaree`) ; le non déclaré est le reste.
 *
 * Le décor, en novembre 2026 :
 * - Abidjan : 1 000 000,50 F déclarés (sticker ST-101, TVA lue : 847 458,05 HT + 152 542,45 TVA),
 *   200 000 F déclarés sans TVA lue (sticker 4471), 300 000 F sans sticker, et un avoir de −50 000 F
 *   sans sticker ;
 * - Bouaké : 80 000 F dont la case sticker porte « - » (pas un sticker) ;
 * - octobre, à Bouaké : 40 000 F déclarés ;
 * - une pièce d'impôt déposée en novembre (TVA de octobre, payée 90 000 F) et une à régler ;
 * - une facture d'une autre entreprise, avec sticker, qui ne doit jamais compter.
 */
class LeRapportDitLeCaDeclareTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $e;

    private Ville $abidjan;

    private Ville $bouake;

    private Site $abj;

    private Site $bke;

    private User $gerant;

    private int $rang = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-25 10:00:00');
        SchemaDisponible::oublier();

        $this->e = Entreprise::create(['nom' => 'Alpha', 'slug' => 'alpha']);
        ProvisionneurEntreprise::creerRoles($this->e);
        $this->abidjan = Ville::create(['entreprise_id' => $this->e->id, 'code' => 'ABJ', 'nom' => 'Abidjan', 'est_actif' => true]);
        $this->bouake = Ville::create(['entreprise_id' => $this->e->id, 'code' => 'BKE', 'nom' => 'Bouaké', 'est_actif' => true]);
        $this->abj = Site::create(['entreprise_id' => $this->e->id, 'ville_id' => $this->abidjan->id, 'code' => 'A1', 'nom' => 'Abidjan Zone 4', 'est_actif' => true]);
        $this->bke = Site::create(['entreprise_id' => $this->e->id, 'ville_id' => $this->bouake->id, 'code' => 'B1', 'nom' => 'Bouaké Centre', 'est_actif' => true]);

        app(PermissionRegistrar::class)->setPermissionsTeamId($this->e->id);
        $this->gerant = User::create([
            'entreprise_id' => $this->e->id, 'name' => 'Gérant', 'email' => 'gerant@alpha.test', 'password' => Hash::make('motdepasse123'),
            'ville_id' => $this->abidjan->id, 'site_id' => $this->abj->id, 'est_actif' => true, 'doit_changer_mot_de_passe' => false,
        ]);
        $this->gerant->assignRole('gerant');
        $this->gerant = $this->gerant->fresh();
        $this->actingAs($this->gerant);

        HabilitationAction::query()->create(['domaine' => 'rapport', 'action' => 'voir', 'role' => null, 'user_id' => $this->gerant->id, 'accorde' => true]);
        HabilitationsDActions::oublier();

        $this->facture($this->abj, '2026-11-10', 1_000_000.50, 'ST-101', ['montant_ht' => '847458.05', 'montant_tva' => '152542.45']);
        $this->facture($this->abj, '2026-11-12', 200_000, '4471');
        $this->facture($this->abj, '2026-11-14', 300_000, null);
        $this->facture($this->abj, '2026-11-15', -50_000, '');
        $this->facture($this->bke, '2026-11-16', 80_000, '-');
        $this->facture($this->bke, '2026-10-05', 40_000, 'ST-88');

        $autre = Entreprise::create(['nom' => 'Bêta', 'slug' => 'beta']);
        $korhogo = Ville::create(['entreprise_id' => $autre->id, 'code' => 'KOR', 'nom' => 'Korhogo', 'est_actif' => true]);
        $kor = Site::create(['entreprise_id' => $autre->id, 'ville_id' => $korhogo->id, 'code' => 'K1', 'nom' => 'Korhogo', 'est_actif' => true]);
        Facture::query()->withoutGlobalScopes()->create(['entreprise_id' => $autre->id, 'site_id' => $kor->id, 'ville_id' => $korhogo->id,
            'numero' => 'FAC-B', 'n_facture' => 'F-B', 'date' => '2026-11-10', 'client' => 'Ailleurs', 'montant' => 999_999, 'n_sticker' => 'ST-9', 'activite' => 'Mécanique']);

        foreach ([['paye', 90_000, 'TVA octobre', 'x1'], ['du', 25_000, 'Patente', 'x2']] as [$statut, $montant, $libelle, $empreinte]) {
            PieceRapport::query()->create(['entreprise_id' => $this->e->id, 'nature' => 'impot', 'statut' => $statut, 'exercice' => 2026,
                'date_piece' => '2026-11-15', 'libelle' => $libelle, 'montant' => $montant, 'compte' => true, 'saisie_manuelle' => true, 'empreinte' => $empreinte]);
        }
        PieceRapport::query()->create(['entreprise_id' => $this->e->id, 'nature' => 'cnps', 'statut' => 'du', 'exercice' => 2026,
            'date_piece' => '2026-11-15', 'libelle' => 'Appel CNPS', 'montant' => 33_000, 'compte' => true, 'saisie_manuelle' => true, 'empreinte' => 'x3']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_un_sticker_fait_une_vente_declaree_et_une_case_sans_chiffre_non(): void
    {
        $this->assertTrue(RapportFinancier::estDeclaree('ST-101'));
        $this->assertTrue(RapportFinancier::estDeclaree('4471'));

        foreach ([null, '', ' ', '-', 'néant', 'SANS'] as $vide) {
            $this->assertFalse(RapportFinancier::estDeclaree($vide), 'Pas un sticker : '.var_export($vide, true));
        }
    }

    public function test_le_global_le_declare_et_le_non_declare_du_mois(): void
    {
        $co = RapportFinancier::pour($this->gerant, 2026, ['periode' => 'mois', 'mois' => '2026-11'])->conformite();

        $ca = RapportFinancier::pour($this->gerant, 2026, ['periode' => 'mois', 'mois' => '2026-11'])->chiffreDAffaires();
        $this->assertSame($ca['total'], $co['global'], 'Le global est celui de l\'onglet Chiffre d\'affaires.');
        $this->assertSame(1_000_000.50 + 200_000 + 300_000 - 50_000 + 80_000, $co['global']);
        $this->assertSame(1_200_000.50, $co['declare'], 'Sans arrondi.');
        $this->assertSame(330_000, $co['nonDeclare'], 'L\'avoir sans sticker diminue le non déclaré ; « - » n\'est pas un sticker.');
        $this->assertSame($co['global'], $co['declare'] + $co['nonDeclare']);
        $this->assertSame(2, $co['nombreDeclare']);
        $this->assertSame(3, $co['nombreNonDeclare']);
        $this->assertEqualsWithDelta(1_200_000.50 / 1_530_000.50, $co['part'], 1e-12);

        $this->assertCount(1, $co['parMois']);
        $this->assertSame(1_200_000.50, $co['parMois'][0]['declare']);
        $this->assertSame(330_000, $co['parMois'][0]['nonDeclare']);

        $villes = collect($co['parVille'])->keyBy('ville');
        $this->assertSame(1_200_000.50, $villes['Abidjan']['declare']);
        $this->assertSame(250_000, $villes['Abidjan']['nonDeclare']);
        $this->assertSame(0, $villes['Bouaké']['declare']);
        $this->assertSame(80_000, $villes['Bouaké']['nonDeclare']);
        $this->assertArrayNotHasKey('Korhogo', $villes->all(), 'Une autre entreprise ne compte jamais.');
    }

    public function test_la_periode_et_le_lieu_sont_ceux_du_rapport(): void
    {
        $exercice = RapportFinancier::pour($this->gerant, 2026)->conformite();
        $this->assertSame(1_240_000.50, $exercice['declare'], 'L\'exercice reprend octobre.');
        $this->assertCount(11, $exercice['parMois'], 'De janvier à novembre.');

        $bouake = RapportFinancier::pour($this->gerant, 2026, ['ville' => $this->bouake->id])->conformite();
        $this->assertSame(40_000, $bouake['declare']);
        $this->assertSame(80_000, $bouake['nonDeclare']);
    }

    public function test_la_tva_du_declare_est_celle_lue_et_jamais_estimee(): void
    {
        $tva = RapportFinancier::pour($this->gerant, 2026, ['periode' => 'mois', 'mois' => '2026-11'])->conformite()['tva'];

        $this->assertTrue($tva['disponible']);
        $this->assertSame(152_542.45, $tva['tva']);
        $this->assertSame(847_458.05, $tva['ht']);
        $this->assertSame(1, $tva['facturesLues']);
        $this->assertSame(1, $tva['facturesNonLues']);
        $this->assertSame(200_000, $tva['ttcNonLu'], 'La facture déclarée sans TVA lue est comptée à part, sans 18 % deviné.');
    }

    public function test_les_pieces_d_impots_deposees(): void
    {
        $imp = RapportFinancier::pour($this->gerant, 2026, ['periode' => 'mois', 'mois' => '2026-11'])->conformite()['impots'];

        $this->assertSame(90_000, $imp['paye']);
        $this->assertSame(25_000, $imp['aRegler']);
        $this->assertSame(['TVA octobre', 'Patente'], $imp['pieces']->pluck('libelle')->sortDesc()->values()->all(), 'La CNPS n\'est pas un impôt.');
    }

    public function test_l_onglet_conformite_s_affiche_sans_tiret_long(): void
    {
        $page = Volt::actingAs($this->gerant)->test('pilotage.rapport')->set(['periode' => 'mois', 'mois' => '2026-11'])->call('aller', 'conformite')->assertOk();

        $page->assertSee('Conformité : CA déclaré et non déclaré')
            ->assertSee('CA déclaré (normalisé)')
            ->assertSee('1 200 000,50')
            ->assertSee('330 000')
            ->assertSee('152 542,45')
            ->assertSee('TVA octobre')
            ->assertSee('non connu')
            ->assertDontSee('999 999');

        $html = $page->html();
        $this->assertStringNotContainsString('—', $html);
        $this->assertStringNotContainsString('Source :', $html);
    }

    public function test_l_assistant_du_rapport_lit_la_conformite(): void
    {
        $outils = new OutilsDeLecture($this->gerant, 2026);
        $this->assertTrue($outils->connait('conformite'));

        $lu = json_decode($outils->executer('conformite', ['periode' => 'mois', 'mois' => '2026-11']), true);
        $this->assertSame(1_200_000.5, $lu['declare']);
        $this->assertSame(330_000, $lu['nonDeclare']);

        $refus = $outils->executer('conformite', ['ville' => 999_999]);
        $this->assertStringStartsWith('Refusé', $refus);
    }

    private function facture(Site $site, string $date, int|float $montant, ?string $sticker, array $plus = []): Facture
    {
        $facture = Facture::create([
            'entreprise_id' => $this->e->id, 'site_id' => $site->id, 'ville_id' => $site->ville_id, 'numero' => 'FAC-'.(++$this->rang),
            'n_facture' => 'F-'.$this->rang, 'date' => $date, 'client' => 'Client '.$this->rang, 'montant' => $montant,
            'activite' => 'Mécanique', 'n_sticker' => $sticker,
        ]);

        // La TVA lue s'écrit par l'écran Écritures (`TvaLueSurLaFacture`), pas par le remplissage du modèle.
        return $plus === [] ? $facture : tap($facture->forceFill($plus))->save();
    }
}
