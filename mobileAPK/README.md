# OMtek Mobile

Ouvrir ce dossier dans Android Studio avec le SDK Android 36 et les Build Tools 36.0.0.
Sous Windows, `gradlew.bat assembleDebug` génère l’APK de débogage dans `app/build/outputs/apk/debug/`.

## Connexion à l’API locale

Garder l’API Symfony démarrée sur le PC. Avec le téléphone branché en USB et le débogage autorisé, ouvrir PowerShell et lancer :

```powershell
& "$env:ANDROID_HOME/platform-tools/adb.exe" -d reverse tcp:8000 tcp:8000
```

Démarrer la variante `debug` depuis Android Studio. Sur **Connexion OMtek**, laisser le port `8000` et entrer les identifiants OMtek. Pour une instance sur un autre port, adapter la commande et le champ dans l’application. Pour l’émulateur, utiliser `-e` au lieu de `-d`. La redirection utilise l’USB et l’API peut rester à l’écoute sur `127.0.0.1` côté PC.

L’accueil connecté donne accès à la recherche des sites autorisés par Symfony, à leurs imprimantes, aux interventions et au stock général. Depuis une fiche site ou la liste des interventions, **Nouvelle intervention** crée un dépannage au statut **À faire** avec un objet et une note facultative. Le stock général affiche les articles sans site client. **Entrée de stock** et **Sortie de stock** ouvrent le choix entre le scan direct d’un QR code, une photo de toute l’étiquette, une image existante et la recherche dans le catalogue. Android lit le texte et les codes sur l’appareil. Symfony compare les valeurs candidates aux références et alias. Vérifier la pièce et la quantité avant de confirmer le mouvement. Les mouvements du stock général nécessitent la migration `Version20261209120000`. Un solde négatif est signalé **Stock à régulariser**. La création connectée nécessite la migration Symfony indiquée ci-dessous. Le serveur OMtek attribue un seul jeton par compte. Utiliser un compte dédié à la recette pour garder la session web ouverte en parallèle.

**Ouvrir la démonstration hors ligne** sur l’écran de connexion permet de tester les saisies locales dans SQLite avec un site fictif et quatre références illustrées par les photos. La synchronisation de ces saisies avec Symfony reste à intégrer.

## Recette du prototype

1. Activer le mode avion puis créer une intervention.
2. Ajouter deux unités de la référence `842564`, dont le solde de départ est 1. Scanner le code EDP ou EAN du carton cyan, ou choisir la référence dans la liste.
3. Vérifier le mouvement de −2 et le solde de −1 avec le message **Stock à régulariser**.
4. Fermer puis relancer l’application. Retrouver la pièce utilisée et terminer l’intervention.
5. Ouvrir le stock, enregistrer une entrée de 1 et vérifier que le solde revient à 0. Une sortie directe doit également apparaître dans l’historique.

## Contrat API pour la synchronisation

Les créations d’intervention et les mouvements de stock acceptent l’en-tête `Idempotency-Key` avec un UUID. Le client devra persister cette clé et le corps JSON avant l’envoi, puis les réutiliser à chaque tentative. Un mouvement lié à une intervention attend l’identifiant serveur de celle-ci. Une réponse de stock avec `stockNeedsReconciliation: true` signale un solde visible négatif.

Appliquer la migration Symfony `Version20261209110000` à l’environnement cible avant l’intégration mobile.
