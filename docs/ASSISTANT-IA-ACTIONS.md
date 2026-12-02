# Assistants IA — comment ajouter une action (26/11)

Les assistants (Rapport, Écritures, module Assistant) partagent un moteur (`MoteurDeConversation`)
et un écran (`commun.assistant-ia`). Ils **lisent** par des outils, et ils **proposent** des gestes
que l'utilisateur confirme. Ce document dit comment ajouter un geste au module Assistant.

## La règle

Aucune action sans confirmation humaine. Le chemin est toujours le même :

1. l'IA appelle l'outil (nom de l'action) avec ses paramètres ;
2. `preparer()` relit les données **dans le périmètre du compte** et rend un récapitulatif
   « avant → après » ; rien n'est écrit ; la proposition est rangée dans `actions_ia` ;
3. l'utilisateur clique **Confirmer** (ou Rejeter) sous la proposition, dans le fil ;
4. le serveur rejoue `autorisee()` et `preparer()`, puis `executer()` — une seule fois (passage
   atomique « proposée » → « en cours ») ;
5. `ActionsConfirmables` trace : « Assistant IA — … : par l'assistant, confirmé par X ».

## Ajouter une action

1. Choisir un geste **qu'un service de l'écran porte déjà**, avec ses verrous. Si la logique vit
   dans le composant Volt, la sortir d'abord dans un service et faire appeler ce service par
   l'écran (exemples : `ObjectifsDeLEntreprise::ecrire`, `TvaLueSurLaFacture::enregistrer`). Une
   action qui réécrirait la règle à côté de l'écran finirait par la contredire.
2. Créer une classe dans `Modules/Noyau/app/IA/Actions/` qui implémente
   `Modules\Noyau\IA\Contrats\ActionConfirmable` :
   - `nom()` : le nom de l'outil, en minuscules ;
   - `description()` : quand l'employer, ce qu'il refuse — c'est ce que lit l'IA ;
   - `parametres()` : le schéma JSON ; désigner une ligne par son identifiant, lu par un outil de lecture ;
   - `autorisee(User)` : **l'habilitation que l'écran demanderait** (`HabilitationsDActions`,
     `AccesALaComptabilite`, rôle) ;
   - `preparer(User, array)` : relire la ligne **depuis le compte** (entreprise, périmètre), lever
     `RefusDAction` avec la phrase à montrer, rendre `['titre', 'lignes' => [['libelle', 'avant', 'apres']], 'avertissement'?]` ;
   - `executer(User, array)` : appeler le service de l'écran ; convertir ses refus en `RefusDAction` ;
     rendre le compte rendu.
3. L'inscrire dans `ActionsConfirmables::CATALOGUE['assistant']`.
4. Si l'IA a besoin de trouver la ligne, ajouter une lecture dans `AgentDeLApplication`
   (`LECTURES_PROPRES`, `outils()`, `lire()`), bornée au périmètre du compte.
5. Écrire l'épreuve : proposée sans rien écrire, exécutée après confirmation, refusée sans
   l'habilitation, refusée hors périmètre (voir `LeModuleAssistantAgitApresConfirmationTest`).

## Ce qu'il ne faut pas faire

- Lire l'entreprise, la ville ou l'atelier dans les paramètres : ils viennent du compte.
- Arrondir un montant : un montant que le service ne sait pas garder exactement est refusé.
- Exécuter dans `preparer()`, ou ailleurs que dans `executer()`.
- Montrer à l'IA un geste que le compte ne pourrait pas faire : `ActionsConfirmables::outils()`
  ne décrit que les actions `autorisee()`.

## Les actions du 26/11

| Outil | Écran d'origine | Habilitation | Service |
|---|---|---|---|
| `supprimer_piece_importee` | Fournisseurs, bouton Supprimer | `pieces_fournisseurs.supprimer` | `SuppressionDUnePieceFournisseur` |
| `relier_prospection_devis` | Correspondances | celle de l'écran (commercial avec sa fiche, responsable) | `ProspectionsPasseesEnDevis::relier` |
| `modifier_objectif` | Objectifs mensuels | rôle gérant | `ObjectifsDeLEntreprise::verifier` / `ecrire` |
| `corriger_client` | Recouvrement › Fusion / correction | `tiers_recouvrement.corriger` | `FusionCorrectionDesTiers::deplacer` |
| `enregistrer_tva_lue` | Écritures, TVA lue | `comptabilite.lire_tva` | `TvaLueSurLaFacture` |

Toutes demandent en plus `assistant.utiliser` et `assistant.agir` (domaine `assistant`).

## Le même geste, depuis Claude (MCP, 01/12)

Une action inscrite dans `ActionsConfirmables::CATALOGUE['assistant']` devient **automatiquement**
un outil du connecteur MCP (`Modules/Noyau/app/Mcp/Support/GestesParMcp.php`), enveloppé par
`Mcp\Outils\GesteParMcp` : même `nom()`, même `description()`, même schéma `parametres()`, même
`autorisee()`, `preparer()` et `executer()`. Il n'y a rien à réécrire, et c'est voulu : un geste ne
doit avoir qu'une règle.

Ce qui change, côté MCP :

1. **Les habilitations** : `mcp.utiliser` et `mcp.ecrire` (personne au départ) remplacent
   `assistant.utiliser` et `assistant.agir` ; l'habilitation propre du geste (`autorisee()`) reste
   exigée.
2. **La confirmation** : il n'y a pas d'écran où cliquer. Le premier appel rend le récapitulatif de
   `preparer()` et un jeton à usage unique, valable dix minutes ; le second, qui le rend, exécute.
3. **La trace** : « MCP : … , par MCP (client X), compte Y », au lieu de « par l'assistant, confirmé
   par X ».

Quand on ajoute une action :

- si elle **n'efface ni ne réécrit** rien (elle remplit une case vide, elle crée une proposition),
  l'ajouter à `GestesParMcp::EN_UN_TEMPS` ; sinon ne rien faire : elle passera en deux temps ;
- si Claude doit trouver la ligne, ajouter sa lecture à `AgentDeLApplication::lire()` **et** à
  `Mcp\Outils\LirePourAgir::LECTURES` (avec le geste qui la justifie) ;
- écrire l'épreuve MCP à côté de celle de l'Assistant (voir `LeConnecteurMcpAgitTest`) : invisible
  sans `mcp.ecrire`, aperçu sans écriture, exécution au jeton, jeton réutilisé ou expiré refusé.

Les gestes des propositions d'écritures (`ProposerDesEcritures`, `ConfirmerUneEcritureProposee`,
`RejeterUneEcritureProposee`) sont des `ActionConfirmable` de `IA/Actions` inscrits seulement dans
`GestesParMcp::ECRITURES` : l'écran Écritures garde ses boutons.

## Les actions de l'Assistant IA des écritures (01/12)

Catalogue `ecritures` : discuter demande `comptabilite.imputer_ia`, chaque geste en plus le sien.

| Outil | Écran d'origine | Habilitation | Service |
|---|---|---|---|
| `modifier_comptes_ecriture` | Imputation par opération, compte d'une ligne | `comptabilite.generer` | `ValidationDesOperations::changerLesComptes` |
| `proposer_lettrage` | Lettrage | `comptabilite.generer` | `LettrageComptable::lettrer` |

Lectures ajoutées à `OutilsComptables` : `operations_a_valider`, `lignes_a_lettrer`. `proposer_ecritures`
accepte `source` / `source_id` : une pièce déjà validée par la règle est refusée, et confirmée, la
pièce est tenue par l'IA (`verrous_ecritures`) — une seule source fait foi.
