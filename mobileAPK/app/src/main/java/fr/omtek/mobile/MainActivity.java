package fr.omtek.mobile;

import android.Manifest;
import android.app.Activity;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.provider.Settings;
import android.app.AlertDialog;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.os.Build;
import android.os.Bundle;
import android.content.Intent;
import android.text.InputType;
import android.view.View;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;

import com.google.zxing.integration.android.IntentIntegrator;
import com.google.zxing.integration.android.IntentResult;

import java.util.List;

public final class MainActivity extends Activity {
    private static final String SITE_NAME = "Site de démonstration";
    private static final int INK = 0xff172d39;
    private static final int MUTED = 0xff475e6a;
    private static final int ACCENT = 0xff00685c;
    private static final int SURFACE = 0xfff0f5f4;

    private enum Page { HOME, SITES, SITE, PRINTERS, JOBS, JOB, STOCK, PROFILE }

    private PrototypeStore store;
    private LinearLayout content;
    private Page page;
    private String currentJob;
    private boolean fromSite;
    private static final int CAMERA_PERMISSION_REQUEST = 201;
    private static final int SCAN_NEW_PART = 2;
    private int scanDirection;
    private final Runnable backAction = this::goBack;
    private BackRegistration backRegistration;

    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        store = new PrototypeStore(this);
        if (state == null || state.getString("page") == null) {
            showHome();
            return;
        }

        scanDirection = state.getInt("scanDirection");
        fromSite = state.getBoolean("fromSite");
        switch (Page.valueOf(state.getString("page"))) {
            case HOME -> showHome();
            case SITES -> showSites();
            case SITE -> showSite();
            case PRINTERS -> showPrinters();
            case JOBS -> showJobs();
            case JOB -> showJob(state.getString("job"));
            case STOCK -> showStock();
            case PROFILE -> showProfile();
        }
    }

    @Override protected void onSaveInstanceState(Bundle state) {
        super.onSaveInstanceState(state);
        state.putString("page", page.name());
        state.putString("job", currentJob);
        state.putBoolean("fromSite", fromSite);
        state.putInt("scanDirection", scanDirection);
    }

    @SuppressWarnings("deprecation")
    @android.annotation.SuppressLint("GestureBackNavigation")
    @Override public void onBackPressed() {
        if (page == Page.HOME) {
            super.onBackPressed();
        } else {
            goBack();
        }
    }

    private void goBack() {
        switch (page) {
            case HOME -> { }
            case SITES, PROFILE -> showHome();
            case SITE -> showSites();
            case PRINTERS -> showSite();
            case JOB -> showJobs();
            case JOBS, STOCK -> {
                if (fromSite) {
                    showSite();
                } else {
                    showHome();
                }
            }
        }
    }

    @Override protected void onDestroy() {
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU && backRegistration != null) {
            backRegistration.unregister();
        }
        store.close();
        super.onDestroy();
    }

    private void screen(Page destination, String title, String context, String backLabel) {
        page = destination;
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            if (destination == Page.HOME && backRegistration != null) {
                backRegistration.unregister();
                backRegistration = null;
            } else if (destination != Page.HOME && backRegistration == null) {
                backRegistration = new BackRegistration(getOnBackInvokedDispatcher(), backAction);
            }
        }
        ScrollView scroll = new ScrollView(this);
        scroll.setBackgroundColor(SURFACE);
        scroll.setFillViewport(true);
        content = new LinearLayout(this);
        content.setOrientation(LinearLayout.VERTICAL);
        scroll.addView(content);
        scroll.setOnApplyWindowInsetsListener((view, insets) -> {
            int padding = dp(20);
            view.setPadding(padding + insets.getSystemWindowInsetLeft(),
                    padding + insets.getSystemWindowInsetTop(),
                    padding + insets.getSystemWindowInsetRight(),
                    padding + insets.getSystemWindowInsetBottom());
            return insets;
        });
        setContentView(scroll);
        if (backLabel != null) {
            button("‹  " + backLabel, this::goBack);
        }
        text(title, 30);
        text(context, 15);
    }

    @android.annotation.TargetApi(Build.VERSION_CODES.TIRAMISU)
    private static final class BackRegistration {
        private final android.window.OnBackInvokedDispatcher dispatcher;
        private final android.window.OnBackInvokedCallback callback;

        BackRegistration(android.window.OnBackInvokedDispatcher dispatcher, Runnable action) {
            this.dispatcher = dispatcher;
            callback = action::run;
            dispatcher.registerOnBackInvokedCallback(
                    android.window.OnBackInvokedDispatcher.PRIORITY_DEFAULT, callback);
        }

        void unregister() {
            dispatcher.unregisterOnBackInvokedCallback(callback);
        }
    }

    private void showHome() {
        fromSite = false;
        currentJob = null;
        screen(Page.HOME, "OMtek Mobile", "Accueil · Données de démonstration sur ce téléphone", null);
        card("Sites", "Consulter les imprimantes, le stock et les interventions par site", this::showSites);
        card("Interventions", "Créer ou suivre une intervention", this::showJobs);
        card("Stock", "Consulter les références et les mouvements", this::showStock);
        card("Profil", "Consulter le profil de démonstration", this::showProfile);
    }

    private void showSites() {
        screen(Page.SITES, "Sites", "1 site disponible", "Accueil");
        card(SITE_NAME, "Voir les imprimantes, le stock et les interventions", this::showSite);
    }

    private void showSite() {
        fromSite = true;
        screen(Page.SITE, SITE_NAME, "Fiche site", "Sites");
        card("Imprimantes", "Consulter le parc du site", this::showPrinters);
        card("Stock", store.parts().size() + " référence(s)", this::showStock);
        card("Interventions", store.jobs().size() + " intervention(s)", this::showJobs);
    }

    private void showPrinters() {
        screen(Page.PRINTERS, "Imprimantes", SITE_NAME, "Fiche site");
        card("Imprimante Ricoh", "Équipement de démonstration", null);
        card("Imprimante Lexmark", "Équipement de démonstration", null);
    }

    private void showProfile() {
        screen(Page.PROFILE, "Profil", "Session de démonstration", "Accueil");
        card("Technicien", "Profil terrain · Données sur ce téléphone", null);
    }

    private void showJobs() {
        currentJob = null;
        screen(Page.JOBS, "Interventions", SITE_NAME, fromSite ? "Fiche site" : "Accueil");
        button("Nouvelle intervention", this::createJob);
        List<PrototypeStore.Job> jobs = store.jobs();
        if (jobs.isEmpty()) {
            text("Aucune intervention sur ce téléphone.", 16);
        }
        for (PrototypeStore.Job job : jobs) {
            card(job.title(), job.closed() ? "Terminée" : "Ouverte", () -> showJob(job.id()));
        }
    }

    private void createJob() {
        LinearLayout form = form();
        EditText title = field(form, "Objet de l’intervention", InputType.TYPE_CLASS_TEXT);
        EditText note = field(form, "Note terrain (facultative)", InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_MULTI_LINE);
        AlertDialog dialog = new AlertDialog.Builder(this).setTitle("Nouvelle intervention")
                .setView(form).setNegativeButton("Annuler", null).setPositiveButton("Enregistrer", null).create();
        dialog.show();
        dialog.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener(view -> {
            String subject = title.getText().toString().trim();
            if (subject.isEmpty()) {
                title.setError("Saisir un objet");
                return;
            }
            String jobId = store.create(subject, note.getText().toString().trim());
            dialog.dismiss();
            showJob(jobId);
        });
    }

    private void showJob(String jobId) {
        PrototypeStore.Job job = store.jobs().stream()
                .filter(row -> row.id().equals(jobId)).findFirst().orElse(null);
        if (job == null) {
            showJobs();
            return;
        }
        currentJob = jobId;
        screen(Page.JOB, job.title(), SITE_NAME, "Interventions");
        text(job.closed() ? "Terminée" : "Ouverte", 16);
        if (!job.note().isEmpty()) {
            text(job.note(), 16);
        }
        if (!job.closed()) {
            button("Ajouter une pièce utilisée", () -> selectInput(jobId, -1));
            button("Terminer l’intervention", () -> new AlertDialog.Builder(this)
                    .setMessage("Terminer cette intervention ?")
                    .setNegativeButton("Annuler", null)
                    .setPositiveButton("Terminer", (dialog, which) -> {
                        store.closeJob(jobId);
                        showJob(jobId);
                    }).show());
        }
        text("Pièces utilisées", 20);
        showHistory(jobId);
    }

    private void showStock() {
        currentJob = null;
        screen(Page.STOCK, "Stock", SITE_NAME, fromSite ? "Fiche site" : "Accueil");
        button("Entrée", () -> selectInput(null, 1));
        button("Sortie", () -> selectInput(null, -1));
        if ((getApplicationInfo().flags & android.content.pm.ApplicationInfo.FLAG_DEBUGGABLE) != 0) {
            button("Scanner une nouvelle pièce · OMtek local", () -> startScan(SCAN_NEW_PART));
        }
        for (PrototypeStore.Part part : store.parts()) {
            card(part.label(), part.code() + " · Quantité " + part.balance()
                    + (part.balance() < 0 ? " · Stock à régulariser" : ""), null);
        }
        text("Historique des mouvements", 20);
        showHistory(null);
    }

    private void showHistory(String jobId) {
        for (PrototypeStore.Movement movement : store.history(jobId)) {
            String quantity = (movement.delta() > 0 ? "+" : "") + movement.delta();
            text(movement.code() + " · " + quantity + " · Solde après mouvement " + movement.balance()
                    + (movement.balance() < 0 ? " · Stock à régulariser" : ""), 16);
        }
    }

    private void selectInput(String jobId, int direction) {
        new AlertDialog.Builder(this).setTitle("Identifier la pièce")
                .setItems(new String[]{"Scanner un QR code ou un code-barres", "Choisir la référence"}, (dialog, index) -> {
                    if (index == 0) {
                        startScan(direction);
                    } else {
                        choosePart(jobId, direction);
                    }
                }).show();
    }

    private void startScan(int direction) {
        scanDirection = direction;
        if (checkSelfPermission(Manifest.permission.CAMERA) == PackageManager.PERMISSION_GRANTED) {
            launchScanner();
        } else {
            requestPermissions(new String[]{Manifest.permission.CAMERA}, CAMERA_PERMISSION_REQUEST);
        }
    }

    private void launchScanner() {
        new IntentIntegrator(this)
                .setDesiredBarcodeFormats("QR_CODE", "CODE_39", "CODE_128", "EAN_13", "UPC_A", "ITF")
                .setPrompt("Visez le QR code ou le code-barres de la référence")
                .setBeepEnabled(false)
                .initiateScan();
    }

    @Override public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] results) {
        super.onRequestPermissionsResult(requestCode, permissions, results);
        if (requestCode != CAMERA_PERMISSION_REQUEST || scanDirection == 0) {
            return;
        }
        if (results.length == 0) {
            scanDirection = 0;
            return;
        }
        if (results[0] == PackageManager.PERMISSION_GRANTED) {
            launchScanner();
            return;
        }
        int direction = scanDirection;
        scanDirection = 0;
        new AlertDialog.Builder(this).setTitle("Autorisation caméra")
                .setMessage("Autorisez la caméra dans les paramètres de l’application pour scanner un code.")
                .setNegativeButton(direction == SCAN_NEW_PART ? "Annuler" : "Choisir la référence",
                        (dialog, which) -> {
                            if (direction != SCAN_NEW_PART) {
                                choosePart(currentJob, direction);
                            }
                        })
                .setPositiveButton("Paramètres", (dialog, which) -> startActivity(
                        new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                                Uri.fromParts("package", getPackageName(), null))))
                .show();
    }

    @Override protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        IntentResult result = IntentIntegrator.parseActivityResult(requestCode, resultCode, data);
        if (result == null) {
            super.onActivityResult(requestCode, resultCode, data);
            return;
        }
        int direction = scanDirection;
        scanDirection = 0;
        if (result.getContents() == null || direction == 0 || (page != Page.JOB && page != Page.STOCK)) {
            return;
        }

        if (direction == SCAN_NEW_PART) {
            showNewPart(result.getContents().trim());
            return;
        }
        String code = result.getContents().trim().toUpperCase(java.util.Locale.ROOT);
        String reference = switch (code) {
            case "4961311968662" -> "842564";
            case "734646741064", "0734646741064" -> "66S0Z00";
            case "D0BM2216" -> "D0BM-2216";
            default -> code;
        };
        PrototypeStore.Part part = store.parts().stream()
                .filter(row -> row.code().equals(reference)).findFirst().orElse(null);
        if (part != null) {
            confirmMove(currentJob, direction, part);
        } else {
            new AlertDialog.Builder(this).setMessage("Code non reconnu. Vérifiez le code de la référence.")
                    .setNegativeButton("Annuler", null)
                    .setPositiveButton("Choisir la référence", (dialog, which) -> choosePart(currentJob, direction))
                    .show();
        }
    }

    private void showNewPart(String scannedCode) {
        LinearLayout form = form();
        EditText reference = field(form, "Référence", InputType.TYPE_CLASS_TEXT);
        reference.setText(scannedCode);
        EditText label = field(form, "Libellé de la pièce", InputType.TYPE_CLASS_TEXT);
        EditText email = field(form, "E-mail du compte OMtek local",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS);
        EditText password = field(form, "Mot de passe OMtek",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD);
        ScrollView scroll = new ScrollView(this);
        scroll.addView(form);
        AlertDialog dialog = new AlertDialog.Builder(this).setTitle("Nouvelle pièce · OMtek local")
                .setMessage("La pièce sera ajoutée au catalogue de la base omtek.")
                .setView(scroll).setNegativeButton("Annuler", null)
                .setPositiveButton("Enregistrer", null).create();
        dialog.show();
        Button save = dialog.getButton(AlertDialog.BUTTON_POSITIVE);
        save.setOnClickListener(view -> {
            String ref = reference.getText().toString().trim();
            String name = label.getText().toString().trim();
            String login = email.getText().toString().trim();
            String secret = password.getText().toString();
            if (ref.isEmpty() || ref.codePointCount(0, ref.length()) > 80) {
                reference.setError("Saisir une référence de 1 à 80 caractères");
                return;
            }
            if (name.isEmpty() || name.codePointCount(0, name.length()) > 255) {
                label.setError("Saisir un libellé de 1 à 255 caractères");
                return;
            }
            if (login.isEmpty() || secret.isEmpty()) {
                (login.isEmpty() ? email : password).setError("Champ requis");
                return;
            }
            save.setEnabled(false);
            save.setText("Enregistrement…");
            dialog.setCancelable(false);
            dialog.getButton(AlertDialog.BUTTON_NEGATIVE).setEnabled(false);
            new Thread(() -> {
                String feedback;
                boolean created = false;
                try {
                    var piece = LocalPartsApi.create(login, secret, ref, name);
                    feedback = "Pièce " + piece.getString("reference") + " enregistrée dans omtek.";
                    created = true;
                } catch (LocalPartsApi.ApiException error) {
                    feedback = switch (error.status) {
                        case 401 -> "Identifiants OMtek invalides ou expirés.";
                        case 403 -> "Le compte doit avoir le droit Pièces et stocks globaux.";
                        case 409 -> "Cette référence existe déjà dans le catalogue OMtek.";
                        default -> "Enregistrement refusé par l’API (HTTP " + error.status + ").";
                    };
                } catch (Exception error) {
                    feedback = "Impossible de confirmer l’enregistrement. Vérifie la connexion USB et l’API locale.";
                }
                String message = feedback;
                boolean success = created;
                runOnUiThread(() -> {
                    if (isFinishing() || isDestroyed() || !dialog.isShowing()) {
                        return;
                    }
                    if (success) {
                        dialog.dismiss();
                        new AlertDialog.Builder(this).setMessage(message).setPositiveButton("OK", null).show();
                    } else {
                        dialog.setMessage(message);
                        save.setText("Enregistrer");
                        save.setEnabled(true);
                        dialog.setCancelable(true);
                        dialog.getButton(AlertDialog.BUTTON_NEGATIVE).setEnabled(true);
                    }
                });
            }, "omtek-piece-create").start();
        });
    }

    private void choosePart(String jobId, int direction) {
        List<PrototypeStore.Part> parts = store.parts();
        String[] labels = parts.stream().map(part -> part.code() + " · " + part.label()).toArray(String[]::new);
        new AlertDialog.Builder(this).setTitle("Choisir une référence")
                .setItems(labels, (dialog, which) -> confirmMove(jobId, direction, parts.get(which)))
                .setNegativeButton("Annuler", null).show();
    }

    private void confirmMove(String jobId, int direction, PrototypeStore.Part part) {
        LinearLayout form = form();
        EditText quantity = field(form, "Quantité", InputType.TYPE_CLASS_NUMBER);
        quantity.setText("1");
        String action = direction > 0 ? "Entrée" : "Sortie";
        AlertDialog dialog = new AlertDialog.Builder(this).setTitle(action + " · " + part.code())
                .setMessage(part.label() + "\nStock actuel sur ce téléphone · " + part.balance())
                .setView(form).setNegativeButton("Annuler", null).setPositiveButton("Confirmer", null).create();
        dialog.show();
        dialog.getButton(AlertDialog.BUTTON_POSITIVE).setOnClickListener(view -> {
            int count;
            try {
                count = Integer.parseInt(quantity.getText().toString().trim());
                if (count < 1) {
                    throw new NumberFormatException();
                }
                store.move(jobId, part, direction * count);
            } catch (NumberFormatException | ArithmeticException exception) {
                quantity.setError("Saisir une quantité positive valide");
                return;
            }
            dialog.dismiss();
            if (jobId == null) {
                showStock();
            } else {
                showJob(jobId);
            }
        });
    }

    private LinearLayout form() {
        LinearLayout form = new LinearLayout(this);
        form.setOrientation(LinearLayout.VERTICAL);
        int padding = Math.round(24 * getResources().getDisplayMetrics().density);
        form.setPadding(padding, 0, padding, 0);
        return form;
    }

    private EditText field(LinearLayout form, String hint, int inputType) {
        EditText input = new EditText(this);
        input.setHint(hint);
        input.setInputType(inputType);
        form.addView(input);
        return input;
    }

    private int dp(int value) {
        return Math.round(value * getResources().getDisplayMetrics().density);
    }

    private void card(String title, String detail, Runnable action) {
        LinearLayout card = new LinearLayout(this);
        card.setOrientation(LinearLayout.VERTICAL);
        card.setPadding(dp(16), dp(12), dp(16), dp(12));
        card.setMinimumHeight(dp(64));
        GradientDrawable background = new GradientDrawable();
        background.setColor(Color.WHITE);
        background.setCornerRadius(dp(14));
        background.setStroke(dp(1), 0xffd5e1de);
        card.setBackground(background);
        TextView heading = new TextView(this);
        heading.setText(title);
        heading.setTextSize(18);
        heading.setTextColor(action == null ? INK : ACCENT);
        heading.setTypeface(null, Typeface.BOLD);
        card.addView(heading);
        TextView description = new TextView(this);
        description.setText(detail);
        description.setTextSize(14);
        description.setTextColor(MUTED);
        description.setPadding(0, dp(4), 0, 0);
        card.addView(description);
        if (action != null) {
            android.util.TypedValue selectable = new android.util.TypedValue();
            getTheme().resolveAttribute(android.R.attr.selectableItemBackground, selectable, true);
            card.setForeground(getDrawable(selectable.resourceId));
            card.setFocusable(true);
            card.setOnClickListener(view -> action.run());
            card.setAccessibilityDelegate(new View.AccessibilityDelegate() {
                @Override public void onInitializeAccessibilityNodeInfo(
                        View host, android.view.accessibility.AccessibilityNodeInfo info) {
                    super.onInitializeAccessibilityNodeInfo(host, info);
                    info.setClassName(Button.class.getName());
                }
            });
        }
        LinearLayout.LayoutParams layout = new LinearLayout.LayoutParams(-1, -2);
        layout.topMargin = dp(10);
        content.addView(card, layout);
    }

    private void text(String label, int size) {
        TextView text = new TextView(this);
        text.setText(label);
        text.setTextSize(size);
        text.setTextColor(size >= 20 ? INK : MUTED);
        if (size >= 20) {
            text.setTypeface(null, Typeface.BOLD);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.P) {
                text.setAccessibilityHeading(true);
            }
        }
        text.setPadding(0, dp(6), 0, dp(6));
        content.addView(text);
    }

    private void button(String label, Runnable action) {
        Button button = new Button(this);
        button.setText(label);
        button.setAllCaps(false);
        button.setOnClickListener((View view) -> action.run());
        content.addView(button);
    }
}
