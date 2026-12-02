<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Volt\Volt;
use Modules\Noyau\Entreprises\Modeles\Entreprise;
use Modules\Noyau\Entreprises\Modeles\Site;
use Modules\Noyau\Entreprises\Modeles\Ville;
use Modules\Noyau\Entreprises\Services\ProvisionneurEntreprise;
use Modules\Noyau\Exploitation\Modeles\Facture;
use Modules\Noyau\Exploitation\Services\Recouvrement;
use Modules\Noyau\Exploitation\Services\SyntheseParAtelier;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Une facture avoirée sort du recouvrement ; l'avoir reste tracé à part — 01/12.
 *
 * **Le signalement du propriétaire, en ligne, après le déploiement du 24/11** :
 *
 * 1. « La facture avoirée se retrouve toujours dans les états du recouvrement du client avec un
 *    solde inchangé. Le but est d'enlever les factures avoirées du recouvrement du client. »
 * 2. « Facture déposée chez SALAM, assureur ALLIANZ : elle ne figure pas chez SALAM / ALLIANZ quand
 *    je clique sur Avoir ; par contre elle figure dans les états du recouvrement du client. »
 * 3. « L'avoir doit être tracé : un bouton Avoirs qui dit voici les avoirs, et sur quelle facture.
 *    Il ne doit plus figurer au recouvrement ni dans l'extrait, mais doit rester tracé. »
 *
 * Ce qui était faux : le reste dû comptait les avoirs depuis le 24/11, mais l'extrait, l'annuaire et
 * les courtiers montrent aussi les comptes soldés — la facture y restait, son avoir compté comme un
 * règlement, et la ligne d'avoir y paraissait en négatif ; l'écran Avoir ne lisait que la colonne
 * `client` des lignes de l'état ; un avoir sans facture désignée ne retirait rien à personne.
 */
class LesAvoirsSortentDuRecouvrementTest extends TestCase
{
    use RefreshDatabase;

    private Entreprise $entreprise;

    private Ville $ville;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        $this->entreprise = Entreprise::create(['nom' => 'Alpha', 'slug' => 'alpha']);
        ProvisionneurEntreprise::creerRoles($this->entreprise);

        $this->ville = Ville::create([
            'entreprise_id' => $this->entreprise->id, 'code' => 'ABJ', 'nom' => 'Abidjan', 'est_actif' => true,
        ]);

        $this->site = Site::create([
            'entreprise_id' => $this->entreprise->id, 'ville_id' => $this->ville->id,
            'code' => 'ABJ-1', 'nom' => 'Abidjan — Site 1', 'est_actif' => true,
        ]);
    }

    /** Le cas 1 du propriétaire, pour le tiers (déposé chez SALAM, assureur ALLIANZ) et pour le client. */
    public function test_la_facture_avoiree_disparait_de_chaque_ecran_du_recouvrement_et_de_l_extrait(): void
    {
        $gerant = $this->compte('gerant');
        $this->actingAs($gerant);

        // Le tiers : la facture est déposée chez SALAM, l'assureur est ALLIANZ, le client un particulier.
        $chezSalam = $this->facture('F-SALAM-AVOIREE', 1_234_567, client: 'KOUAME', deposeChez: 'SALAM', assureur: 'ALLIANZ');
        $this->facture('F-SALAM-OUVERTE', 300_000, client: 'YAO', deposeChez: 'SALAM', assureur: 'ALLIANZ');
        // Le client : c'est lui qui paie (aucun tiers).
        $duClient = $this->facture('F-DIOM-AVOIREE', 765_432, client: 'DIOMANDE');
        $this->facture('F-DIOM-OUVERTE', 111_111, client: 'DIOMANDE');

        // Par le vrai bouton « Avoir », en cherchant le tiers payant — ce que l'écran refusait.
        $this->avoirParLeBouton('SALAM', $chezSalam, '1234567');
        $this->avoirParLeBouton('DIOMANDE', $duClient, '765432');

        $absents = ['F-SALAM-AVOIREE', 'F-DIOM-AVOIREE', 'AV-F-SALAM-AVOIREE', 'AV-F-DIOM-AVOIREE',
            montant_nombre(1_234_567), montant_nombre(765_432), 'KOUAME'];

        $pages = [
            route('recouvrement.saisie'), route('recouvrement.synthese'), route('recouvrement.balance'),
            route('recouvrement.courtiers'), route('recouvrement.clients'), route('recouvrement.tableau-de-bord'),
            route('recouvrement.dossier', 'SALAM'), route('recouvrement.dossier', 'DIOMANDE'),
            route('recouvrement.extrait', ['tiers' => 'SALAM']), route('recouvrement.extrait', ['tiers' => 'DIOMANDE']),
            route('recouvrement.relances'),
        ];

        foreach ($pages as $page) {
            $reponse = $this->get($page)->assertOk();

            foreach ($absents as $texte) {
                $reponse->assertDontSee($texte, false);
            }
        }

        // L'extrait garde les factures ouvertes de chacun, au bon reste.
        $this->get(route('recouvrement.extrait', ['tiers' => 'SALAM']))->assertSee('F-SALAM-OUVERTE')->assertSee(montant_nombre(300_000));
        $this->get(route('recouvrement.extrait', ['tiers' => 'DIOMANDE']))->assertSee('F-DIOM-OUVERTE')->assertSee(montant_nombre(111_111));

        // Les documents emportés disent la même chose que l'écran.
        foreach (['balance', 'clients', 'portefeuille', 'courtiers'] as $document) {
            $contenu = $this->get(route('recouvrement.telecharger', ['document' => $document, 'format' => 'word']))->assertOk()->getContent();
            $this->assertStringNotContainsString('KOUAME', $contenu);
        }

        foreach (['SALAM' => 'F-SALAM-AVOIREE', 'DIOMANDE' => 'F-DIOM-AVOIREE'] as $tiers => $numero) {
            $contenu = $this->get(route('recouvrement.telecharger', ['document' => 'extrait', 'tiers' => $tiers, 'format' => 'word']))
                ->assertOk()->getContent();
            $this->assertStringNotContainsString($numero, $contenu);
            $this->assertStringNotContainsString('AV-'.$numero, $contenu);
        }

        // Les services : ni la facture, ni sa ligne d'avoir, nulle part.
        $ids = Facture::query()->whereIn('n_facture', ['F-SALAM-AVOIREE', 'F-DIOM-AVOIREE', 'AV-F-SALAM-AVOIREE', 'AV-F-DIOM-AVOIREE'])->pluck('id')->all();
        $this->assertCount(4, $ids);
        $this->assertSame([], array_values(array_intersect($ids, Recouvrement::factures()->pluck('id')->all())));
        $this->assertSame([], array_values(array_intersect($ids, Recouvrement::lignesDeCreance()->pluck('id')->all())));
        $this->assertSame(411_111, Recouvrement::kpis(Recouvrement::lignesOuvertes(), now())['reste']);
        $this->assertArrayNotHasKey('KOUAME', Recouvrement::annuaireDesTiers(now())->keyBy('tiers')->all());

        // Et l'avoir reste tracé : la fusion / correction voit encore tout d'un nom.
        $this->assertContains($chezSalam->id, Recouvrement::lignesDeCreance(avoirsCompris: true)->pluck('id')->all());
    }

    /** Une facture avoirée en partie reste, son reste réduit ; l'avoir n'est pas compté comme un règlement. */
    /**
     * « Faire un avoir » depuis l'extrait du recouvrement (02/12) : le lien ouvre le même panneau que
     * l'état des impayés, sur ce tiers ; l'avoir fait là sort la facture des deux côtés.
     */
    public function test_l_extrait_ouvre_le_meme_avoir_sur_son_tiers(): void
    {
        $this->actingAs($this->compte('gerant'));
        $facture = $this->facture('F-SALAM-EXTRAIT', 500_000, client: 'KOUAME', deposeChez: 'SALAM', assureur: 'ALLIANZ');

        $lien = route('impayes', ['avoir' => 1, 'tiers' => 'SALAM']);
        $this->get(route('recouvrement.extrait', ['tiers' => 'SALAM']))->assertOk()
            ->assertSee('Faire un avoir')->assertSee(e($lien), false);
        $this->get($lien)->assertOk()->assertSee('F-SALAM-EXTRAIT');

        $this->avoirParLeBouton('SALAM', $facture, '500000');
        $this->get(route('recouvrement.extrait', ['tiers' => 'SALAM']))->assertDontSee('F-SALAM-EXTRAIT');
    }

    public function test_un_avoir_partiel_reduit_le_reste_sans_passer_pour_un_reglement(): void
    {
        $this->actingAs($this->compte('gerant'));

        $facture = $this->facture('F-NSIA-1', 1_000_000, client: 'BAMBA', assureur: 'NSIA');
        $this->avoirParLeBouton('NSIA', $facture, '250000.5');

        $attendu = 749_999.5;

        $lue = Recouvrement::factures()->firstWhere('id', $facture->id);
        $this->assertNotNull($lue);
        $this->assertSame($attendu, Recouvrement::reste($lue));
        $this->assertSame($attendu, Recouvrement::montantNet($lue));

        $annuaire = Recouvrement::annuaireDesTiers(now())->keyBy('tiers');
        $this->assertSame($attendu, $annuaire['NSIA']['facture']);
        $this->assertSame(0, $annuaire['NSIA']['regle']);
        $this->assertSame($attendu, $annuaire['NSIA']['reste']);
        $this->assertSame(1, $annuaire['NSIA']['factures']);

        // L'extrait : la facture, sa colonne Avoir, un réglé nul, le reste réduit.
        $this->get(route('recouvrement.extrait', ['tiers' => 'NSIA']))->assertOk()
            ->assertSee('F-NSIA-1')->assertSee('Avoir')
            ->assertSee(montant_nombre(-250_000.5))->assertSee(montant_nombre($attendu))
            ->assertDontSee('AV-F-NSIA-1');

        $contenu = $this->get(route('recouvrement.telecharger', ['document' => 'extrait', 'tiers' => 'NSIA', 'format' => 'word']))->getContent();
        $this->assertStringContainsString(montant_nombre($attendu), $contenu);
        $this->assertStringNotContainsString('AV-F-NSIA-1', $contenu);

        // Les restes écrits en SQL hors du recouvrement (synthèse par atelier, comptabilité,
        // banques) comptaient `montant − encaissé` : ils déduisent l'avoir aussi.
        $synthese = SyntheseParAtelier::impayes(collect([$this->site]), '2026-01-01', '2026-12-31', '', null, [$this->ville->id]);
        $this->assertSame($attendu, montant_de($synthese->sum('reste')));
    }

    /** Le cas 2 : une facture saisie hors de l'état, déposée chez SALAM, assureur ALLIANZ. */
    public function test_l_ecran_avoir_retrouve_la_facture_par_son_tiers_payant_son_client_ou_son_numero(): void
    {
        $this->actingAs($this->compte('gerant'));

        // Saisie dans l'application (bloc « Facture » du recouvrement) : pas d'année d'état.
        $facture = Facture::withoutGlobalScopes()->create([
            'entreprise_id' => $this->entreprise->id, 'site_id' => $this->site->id,
            'date' => '2026-02-10', 'n_facture' => 'SAL-0077', 'client' => 'KOUAME',
            'depose_chez' => 'SALAM', 'assureur' => 'ALLIANZ', 'activite' => 'Sinistre', 'montant' => 480_000,
        ]);
        $this->assertContains($facture->id, Recouvrement::lignesOuvertes()->pluck('id')->all());

        $ecran = Volt::test('pilotage.impayes-avoir');
        $noms = array_keys($ecran->instance()->clients);
        foreach (['SALAM', 'ALLIANZ', 'KOUAME'] as $nom) {
            $this->assertContains($nom, $noms);
        }

        foreach (['SALAM', 'ALLIANZ', 'KOUAME'] as $nom) {
            $this->assertSame([$facture->id], Volt::test('pilotage.impayes-avoir')->set('client', $nom)
                ->instance()->factures->pluck('id')->all(), "par « {$nom} »");
        }

        $this->assertSame([$facture->id], Volt::test('pilotage.impayes-avoir')->set('numeroCherche', '0077')
            ->instance()->factures->pluck('id')->all());

        // Le nom reçu par l'adresse (« Faire un avoir ») n'est qu'une recherche.
        $this->get(route('impayes', ['avoir' => 1, 'tiers' => 'ALLIANZ']))->assertOk()->assertSee('SAL-0077');

        Volt::test('pilotage.impayes-avoir')->set('client', 'ALLIANZ')
            ->set('cochees', [(string) $facture->id])->set('montant', '480000')
            ->call('enregistrer')->assertHasNoErrors();

        $avoir = Facture::withoutGlobalScopes()->where('avoir_de_id', $facture->id)->sole();
        $this->assertSame(-480_000, $avoir->montant);
        // La facture n'était pas à l'état : son avoir n'y entre pas en créance négative.
        $this->assertNull($avoir->exercice_impayes);
        $this->assertNotContains($facture->id, Recouvrement::factures()->pluck('id')->all());
        $this->assertArrayNotHasKey('SALAM', Recouvrement::tiersAvecFacture());
    }

    /** Le cas 3 : la liste des avoirs, sa facture d'origine, son auteur ; filtres, pages, accès. */
    public function test_la_liste_des_avoirs_dit_chaque_avoir_et_sa_facture(): void
    {
        $gerant = $this->compte('gerant');
        $this->actingAs($gerant);

        $facture = $this->facture('F-ORIG-9', 600_000, client: 'KONE', deposeChez: 'SALAM', assureur: 'ALLIANZ');
        $this->avoirParLeBouton('SALAM', $facture, '600000');
        $this->avoirLibre('AV-CLASSEUR-3', -90_000, 'TRAORE');

        $this->get(route('impayes'))->assertOk()->assertSee(route('impayes.avoirs'), false);

        $this->get(route('impayes.avoirs'))->assertOk()
            ->assertSee('AV-F-ORIG-9')->assertSee('F-ORIG-9')->assertSee(route('impayes.detail', $facture->id), false)
            ->assertSee('KONE')->assertSee('SALAM')->assertSee('Compte gerant')
            ->assertSee(montant_nombre(-600_000))
            ->assertSee('AV-CLASSEUR-3')->assertSee('Sans facture désignée');

        $this->get(route('impayes.avoirs', ['rattachement' => 'libre']))->assertOk()
            ->assertSee('AV-CLASSEUR-3')->assertDontSee('AV-F-ORIG-9');

        // On retrouve un avoir par le numéro de la facture qu'il corrige.
        $this->get(route('impayes.avoirs', ['recherche' => 'F-ORIG']))->assertOk()
            ->assertSee('AV-F-ORIG-9')->assertDontSee('AV-CLASSEUR-3');

        // Vingt par page, tournées par `$set`.
        foreach (range(1, 22) as $i) {
            $this->avoirLibre('AV-SERIE-'.$i, -1_000 - $i, 'SERIE');
        }
        $liste = Volt::test('pilotage.impayes-avoirs')->set('recherche', 'AV-SERIE');
        $this->assertSame(22, $liste->instance()->totaux['nombre']);
        $this->assertCount(20, $liste->instance()->avoirs);
        $this->assertCount(2, $liste->set('page', 2)->instance()->avoirs);

        // L'équipe du recouvrement lit ; le commercial, à qui l'état des impayés est fermé, non.
        $this->actingAs($this->compte('agent_recouvrement'))->get(route('impayes.avoirs'))->assertOk();
        $this->assertNotSame(200, $this->actingAs($this->compte('commercial'))->get(route('impayes.avoirs'))->status());
        Volt::actingAs($this->compte('commercial', 'commercial2'))->test('pilotage.impayes-avoirs')->assertForbidden();
    }

    /** La commande de constat n'écrit rien ; `--appliquer` ne prend que le cas sûr. */
    public function test_le_constat_des_avoirs_libres_n_ecrit_rien_et_n_applique_que_le_sur(): void
    {
        // Sûr : même montant, même client, même plaque.
        $x = $this->facture('F-KONE-1', 500_000, client: 'KONE', immatriculation: 'AB-123-CD', date: '2026-02-01');
        $sur = $this->avoirLibre('AVL-1', -500_000, 'KONE', immatriculation: 'AB 123 CD', date: '2026-03-10');
        // Probable : même montant, même tiers, aucun second indice.
        $this->facture('F-TRAO-1', 200_000, client: 'TRAORE', assureur: 'SUNU', date: '2026-02-01');
        $probable = $this->avoirLibre('AVL-2', -200_000, 'X', assureur: 'SUNU', date: '2026-02-20');
        // Aucune : rien au même montant.
        $aucune = $this->avoirLibre('AVL-3', -99_999, 'ZZZ', date: '2026-02-20');

        $avant = Facture::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all();

        $this->artisan('avoirs:rattacher', ['--details' => true])
            ->expectsOutputToContain('Mode constat')
            ->assertSuccessful();

        $this->assertSame($avant, Facture::withoutGlobalScopes()->orderBy('id')->get()->map->getAttributes()->all());

        $this->artisan('avoirs:rattacher', ['--appliquer' => true])->assertSuccessful();

        $this->assertSame($x->id, $sur->fresh()->avoir_de_id);
        $this->assertNull($probable->fresh()->avoir_de_id);
        $this->assertNull($aucune->fresh()->avoir_de_id);

        // Rattaché, l'avoir solde sa facture : elle sort du recouvrement.
        $this->actingAs($this->compte('gerant'));
        $this->assertNotContains($x->id, Recouvrement::factures()->pluck('id')->all());

        // Un second passage ne réécrit rien.
        $this->artisan('avoirs:rattacher', ['--appliquer' => true])->assertSuccessful();
        $this->assertSame($x->id, $sur->fresh()->avoir_de_id);
    }

    private function facture(string $numero, int|float $montant, string $client, ?string $deposeChez = null, ?string $assureur = null,
        ?string $immatriculation = null, string $date = '2026-02-10'): Facture
    {
        return Facture::withoutGlobalScopes()->create([
            'entreprise_id' => $this->entreprise->id, 'site_id' => $this->site->id, 'ville_id' => $this->ville->id,
            'date' => $date, 'date_reception' => $date, 'n_facture' => $numero, 'immatriculation' => $immatriculation,
            'client' => $client, 'depose_chez' => $deposeChez, 'assureur' => $assureur,
            'activite' => 'Mécanique', 'montant' => $montant, 'exercice_impayes' => 2026,
        ]);
    }

    /** Une ligne négative du classeur : un avoir sans facture désignée. */
    private function avoirLibre(string $numero, int|float $montant, string $client, ?string $assureur = null,
        ?string $immatriculation = null, string $date = '2026-03-01'): Facture
    {
        return Facture::withoutGlobalScopes()->create([
            'entreprise_id' => $this->entreprise->id, 'site_id' => $this->site->id, 'ville_id' => $this->ville->id,
            'date' => $date, 'n_facture' => $numero, 'client' => $client, 'assureur' => $assureur,
            'immatriculation' => $immatriculation, 'activite' => 'Mécanique', 'montant' => $montant,
            'est_avoir' => true, 'exercice_impayes' => 2026,
        ]);
    }

    private function avoirParLeBouton(string $nom, Facture $facture, string $montant): void
    {
        Volt::test('pilotage.impayes-avoir')
            ->set('client', $nom)
            ->set('cochees', [(string) $facture->id])
            ->set('montant', $montant)
            ->call('enregistrer')
            ->assertHasNoErrors();
    }

    private function compte(string $role, ?string $identifiant = null): User
    {
        app(PermissionRegistrar::class)->setPermissionsTeamId($this->entreprise->id);

        $compte = User::create([
            'entreprise_id' => $this->entreprise->id, 'name' => 'Compte '.$role,
            'email' => ($identifiant ?? $role).'@alpha.test', 'password' => Hash::make('motdepasse123'),
            'ville_id' => $this->ville->id, 'site_id' => $this->site->id,
            'est_actif' => true, 'doit_changer_mot_de_passe' => false,
        ]);

        $compte->assignRole($role);

        return $compte->fresh();
    }
}
