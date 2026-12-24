# creer-1000-applications-texte-et-image-avec-agnes-ai — copie de Mahamat

## À quoi correspond ce code
Un seul gros `index.php` : **Forge IA, un constructeur d'applications par description**. On décrit l'outil voulu (« une app qui lit 50 photos de tickets de caisse… »), l'IA analyse le besoin, pose des questions de clarification, propose entrées/sorties/capacités/limites, puis construit une application HTML téléchargeable et réouvrable, avec modèles prêts à l'emploi, revue d'améliorations et mode Lot (une exécution par ligne ou par image, simultanéité réglable). Réglages fins : clés Agnes en parallèle chacune avec son RPM, requêtes simultanées par clé, modèles texte/vision/image au choix, diagnostic texte/vision/image, détection des modèles du compte, journal des appels, exports .md/.txt/CSV/JSON.

On s'en sert ainsi : 1) servir `index.php` en PHP ; 2) coller ses clés Agnes avec leur RPM et tester le parallélisme ; 3) décrire l'application, répondre aux questions ; 4) construire, ouvrir, télécharger le HTML ; 5) itérer par la revue ou repartir d'un modèle.

Clés API : Agnes (`https://apihub.agnes-ai.com/v1`, texte/vision `agnes-3.0-flash` et variantes, image `agnes-image-2.1/2.5/3.0-flash`). Limites visibles : serveur PHP requis, applications générées à vérifier avant tout usage client (qualité variable), gros fichier unique difficile à maintenir.

Utilité pour Mahamat : **une des briques les plus proches de son outil autonome** — décrire un besoin, obtenir un outil, clés en parallèle avec RPM individuel, journal et diagnostic. À étudier pour la Forge de sites commerces, sans promettre que l'app générée est finie sans test.

## Fonctionnalités (d'après l'origine)
Voir description ci-dessus et README d'origine s'il existe. Ne pas supposer de fonction non présente dans les fichiers.

## Comment le lancer
PHP/SQLite : lancer avec Laragon (dossier dans C:\laragon\www) ou `php -S localhost:8787`, puis ouvrir http://localhost:8787. Vérifier les extensions PDO/SQLite.

## Prérequis et clés
- Clés API Agnes et/ou Mistral de Mahamat, à coller uniquement dans les réglages de l'outil ou en variable locale, jamais en dur dans le code, jamais dans GitHub.
- Connexion internet pour les API Agnes/Mistral, sauf moteur local.
- Respecter les quotas fournisseurs : parallélisme oui, contournement non.

## Origine exacte
- Auteur : Laurent Voanh
- Dépôt d'origine : LaurentVoanhcool/creer-1000-applications-texte-et-image-avec-agnes-ai
- Lien source : https://github.com/LaurentVoanhcool/creer-1000-applications-texte-et-image-avec-agnes-ai
- Copie prévue : https://github.com/mahamattahir37200-spec/creer-1000-applications-texte-et-image-avec-agnes-ai
- Date de copie préparée : 17 décembre 2026
- Licence écrite dans le dépôt d'origine : aucune détectée. Autorisation publique de copier et améliorer rapportée par Mahamat (vidéos TikTok de Laurent) ; trace à conserver. Usage personnel de Mahamat, pas de vente du code, pas de publication sous le nom de Laurent.

## Problèmes détectés et corrections
Aucune clé réelle détectée au scan du 17/12/2026 (seuls des exemples fictifs de format sk- dans les placeholders, le cas échéant). Aucune correction de code faite : copie telle quelle selon la règle de Mahamat.


## À quoi ça peut servir dans ton outil autonome
Brique agents / chat llm / orchestration de l'outil autonome.
