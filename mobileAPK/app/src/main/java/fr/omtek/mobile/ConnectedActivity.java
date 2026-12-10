package fr.omtek.mobile;

import android.Manifest;
import android.app.Activity;
import android.app.AlertDialog;
import android.content.ClipData;
import android.content.pm.PackageManager;
import android.net.Uri;
import android.provider.MediaStore;
import android.widget.Toast;

import androidx.core.content.FileProvider;

import android.content.Intent;
import android.content.pm.ApplicationInfo;
import android.graphics.Typeface;
import android.content.res.ColorStateList;
import android.graphics.drawable.GradientDrawable;
import android.graphics.drawable.RippleDrawable;
import android.graphics.drawable.StateListDrawable;
import android.view.Gravity;
import android.widget.ImageView;
import android.os.Bundle;
import android.text.InputType;
import android.text.Editable;
import android.text.TextWatcher;
import android.text.InputFilter;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.File;
import java.io.IOException;
import java.text.Normalizer;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.Locale;
import java.util.UUID;
import java.util.concurrent.Callable;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.function.Consumer;

public final class ConnectedActivity extends Activity {
    private final ExecutorService network = Executors.newSingleThreadExecutor();
    private LinearLayout content;
    private Runnable back;
    private OmtekApi.Session session;
    private static final int CAPTURE_LABEL = 410;
    private static final int OPEN_LABEL = 411;
    private static final int LABEL_PERMISSION = 412;
    private static final int CODE_PERMISSION = 413;
    private static final int SCAN_CODE = 414;
    private static final int RAPID_PERMISSION = 415;
    private static final int SCAN_BASKET = 416;
    private final ArrayList<BasketLine> basket = new ArrayList<>();
    private boolean basketVisible;
    private int basketDirection;
    private boolean submittingBasket;
    private long basketUser;
    private int basketPort;

    private static final class BasketLine {
        final String code;
        final String key;
        int quantity;
        JSONArray matches;
        JSONObject part;
        boolean attempted;

        BasketLine(String code, int quantity, String key) {
            this.code = code;
            this.quantity = quantity;
            this.key = key;
        }
    }
    private int screenVersion;
    private int stockDirection;
    private String labelPhotoName;
    private boolean savingStock;
    private LinearLayout stockResults;
    private EditText stockSearch;

    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        session = (OmtekApi.Session) getLastNonConfigurationInstance();
        if (session == null) {
            login("");
        } else if (state != null && state.getInt("stockDirection") != 0) {
            labelPhotoName = state.getString("labelPhotoName");
            int direction = state.getInt("stockDirection");
            ArrayList<Bundle> rows = state.getParcelableArrayList("stockBasket");
            if (rows != null) {
                for (Bundle row : rows) {
                    try {
                        BasketLine line = new BasketLine(row.getString("code"), row.getInt("quantity"), row.getString("key"));
                        if (row.containsKey("matches")) {
                            line.matches = new JSONArray(row.getString("matches"));
                        }
                        if (row.containsKey("part")) {
                            line.part = new JSONObject(row.getString("part"));
                        }
                        line.attempted = row.getBoolean("attempted");
                        basket.add(line);
                    } catch (org.json.JSONException invalid) {
                        basket.clear();
                        break;
                    }
                }
            }
            basketDirection = state.getInt("basketDirection");
            basketUser = state.getLong("basketUser");
            basketPort = state.getInt("basketPort");
            if (state.getBoolean("basketVisible")) {
                showBasket(direction);
            } else {
                stockMove(direction);
            }
        } else {
            home();
        }
    }

    @Override protected void onSaveInstanceState(Bundle state) {
        super.onSaveInstanceState(state);
        state.putInt("stockDirection", stockDirection != 0 || basket.isEmpty() ? stockDirection : basketDirection);
        state.putString("labelPhotoName", labelPhotoName);
        state.putBoolean("basketVisible", basketVisible);
        state.putInt("basketDirection", basketDirection);
        state.putLong("basketUser", basketUser);
        state.putInt("basketPort", basketPort);
        ArrayList<Bundle> rows = new ArrayList<>();
        for (BasketLine line : basket) {
            Bundle row = new Bundle();
            row.putString("code", line.code);
            row.putInt("quantity", line.quantity);
            row.putString("key", line.key);
            row.putBoolean("attempted", line.attempted);
            if (line.matches != null) {
                row.putString("matches", line.matches.toString());
            }
            if (line.part != null) {
                row.putString("part", line.part.toString());
            }
            rows.add(row);
        }
        state.putParcelableArrayList("stockBasket", rows);
    }

    @Override public Object onRetainNonConfigurationInstance() {
        return session;
    }

    @Override protected void onDestroy() {
        network.shutdown();
        super.onDestroy();
    }

    @SuppressWarnings("deprecation")
    @Override public void onBackPressed() {
        if (back == null) {
            super.onBackPressed();
        } else {
            back.run();
        }
    }

    private void login(String notice) {
        screen("Connexion", null, true);
        text("API locale via USB", 16);
        EditText email = field("Adresse e-mail", InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS);
        EditText password = field("Mot de passe", InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD);
        password.setTransformationMethod(android.text.method.PasswordTransformationMethod.getInstance());
        EditText port = field("Port de l’API", InputType.TYPE_CLASS_NUMBER);
        port.setText(Integer.toString(getPreferences(MODE_PRIVATE).getInt("apiPort", 8000)));
        TextView status = text(notice, 15);
        Button submit = primaryButton("Se connecter", () -> {});
        submit.setOnClickListener(view -> {
            String address = email.getText().toString().trim();
            String secret = password.getText().toString();
            if (address.isEmpty() || secret.isEmpty()) {
                status.setText("Renseigne ton adresse e-mail et ton mot de passe.");
                return;
            }
            int apiPort;
            try {
                apiPort = Integer.parseInt(port.getText().toString());
                if (apiPort < 1 || apiPort > 65535) {
                    throw new NumberFormatException();
                }
            } catch (NumberFormatException error) {
                port.setError("Saisis un port de 1 à 65535.");
                return;
            }
            submit.setEnabled(false);
            status.setText("Connexion…");
            run(() -> new OmtekApi(apiPort).login(address, secret), connected -> {
                getPreferences(MODE_PRIVATE).edit().putInt("apiPort", apiPort).apply();
                if (!basket.isEmpty() && (basketUser != connected.user().optLong("id") || basketPort != apiPort)) {
                    basket.clear();
                }
                session = connected;
                password.setText("");
                home();
            }, error -> {
                submit.setEnabled(true);
                status.setText(error instanceof OmtekApi.HttpError http && http.status == 401
                        ? "Adresse e-mail ou mot de passe incorrect." : message(error));
            });
        });
        if ((getApplicationInfo().flags & ApplicationInfo.FLAG_DEBUGGABLE) != 0) {
            button("Ouvrir la démonstration hors ligne", () -> startActivity(new Intent(this, MainActivity.class)));
        }
    }

    private void home() {
        screen("Accueil", null, true);
        JSONObject user = session.user();
        String fullName = (value(user, "firstName") + " " + value(user, "lastName")).trim();
        text(fullName.isEmpty() ? value(user, "email") : fullName, 18);
        navigationCard("Sites", "Rechercher un site et ses imprimantes", this::sites);
        navigationCard("Interventions", "Consulter ou créer une intervention", () -> jobs(null, "", this::home));
        navigationCard("Stock général", "Consulter le stock et saisir un mouvement", () -> stock(1));
        navigationCard("Profil", "Accéder à ton compte", this::profile);
    }

    private void profile() {
        screen("Profil", this::home);
        text(value(session.user(), "email"), 18);
        button("Se déconnecter", () -> {
            OmtekApi.Session current = session;
            session = null;
            basket.clear();
            network.execute(() -> {
                try {
                    current.logout();
                } catch (Exception ignored) {
                    // Local sign-out also works if the USB link was disconnected.
                }
            });
            login("");
        });
    }

    private void sites() {
        chooseSite("Sites", this::home, row -> site(row.optLong("id"), value(row, "nom")));
    }

    private void chooseSite(String heading, Runnable previous, Consumer<JSONObject> open) {
        screen(heading, previous);
        EditText search = field("Rechercher un site", InputType.TYPE_CLASS_TEXT);
        search.setEnabled(false);
        OmtekApi.Session current = session;
        load(() -> current.list("/sites"), rows -> {
            LinearLayout results = new LinearLayout(this);
            results.setOrientation(LinearLayout.VERTICAL);
            content.addView(results);
            Runnable filter = () -> renderSites(rows, results, search.getText().toString(), open);
            search.addTextChangedListener(new TextWatcher() {
                @Override public void beforeTextChanged(CharSequence value, int start, int count, int after) {}
                @Override public void onTextChanged(CharSequence value, int start, int before, int count) {
                    filter.run();
                }
                @Override public void afterTextChanged(Editable value) {}
            });
            search.setEnabled(true);
            filter.run();
        }, () -> chooseSite(heading, previous, open));
    }

    private void renderSites(JSONArray rows, LinearLayout results, String query, Consumer<JSONObject> open) {
        results.removeAllViews();
        String term = searchKey(query);
        each(rows, site -> {
            String name = value(site, "nom");
            if (searchKey(name).contains(term)) {
                results.addView(actionButton(name, () -> open.accept(site)));
            }
        });
        if (results.getChildCount() == 0) {
            results.addView(label(rows.length() == 0 ? "Aucun site accessible." : "Aucun site correspondant.", 16));
        }
    }

    private static String searchKey(String value) {
        return Normalizer.normalize(value.trim().toLowerCase(Locale.ROOT), Normalizer.Form.NFD)
                .replaceAll("\\p{M}+", "");
    }

    private void site(long id, String name) {
        screen(name, this::sites);
        button("Imprimantes", () -> printers(id, name));
        button("Interventions", () -> jobs(id, name, () -> site(id, name)));
        button("Nouvelle intervention", () -> createJob(id, name, () -> site(id, name)));
    }

    private void printers(long id, String name) {
        screen("Imprimantes", () -> site(id, name));
        text(name, 18);
        OmtekApi.Session current = session;
        load(() -> current.detail("/sites/" + id + "/detail").getJSONArray("imprimantes"), rows -> {
            if (rows.length() == 0) {
                text("Aucune imprimante gérée.", 16);
            }
            each(rows, printer -> {
                text(value(printer, "modele"), 18);
                line(printer, "numeroSerie", "N° de série");
                line(printer, "emplacement", "Emplacement");
            });
        }, () -> printers(id, name));
    }

    private void jobs(Long siteId, String name, Runnable previous) {
        screen("Interventions", previous);
        if (!name.isEmpty()) {
            text(name, 18);
        }
        OmtekApi.Session current = session;
        Runnable reload = () -> jobs(siteId, name, previous);
        primaryButton("Nouvelle intervention", () -> {
            if (siteId == null) {
                chooseSite("Site de l’intervention", reload,
                        site -> createJob(site.optLong("id"), value(site, "nom"), reload));
            } else {
                createJob(siteId, name, reload);
            }
        });
        String path = siteId == null ? "/interventions" : "/interventions?siteId=" + siteId;
        load(() -> current.list(path), rows -> {
            if (rows.length() == 0) {
                text("Aucune intervention.", 16);
            }
            each(rows, job -> {
                JSONObject site = job.optJSONObject("site");
                String label = value(job, "title") + " · " + jobStatus(value(job, "statut"));
                if (siteId == null && site != null) {
                    label += "\n" + value(site, "nom");
                }
                button(label, () -> job(job.optLong("id"), () -> jobs(siteId, name, previous)));
            });
        }, () -> jobs(siteId, name, previous));
    }

    private void createJob(long siteId, String name, Runnable previous) {
        screen("Nouvelle intervention", previous);
        text(name + " · Dépannage", 18);
        EditText title = field("Objet de l’intervention", InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_CAP_SENTENCES);
        title.setFilters(new InputFilter[]{new InputFilter.LengthFilter(160)});
        EditText note = field("Note terrain (facultative)", InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_MULTI_LINE);
        note.setSingleLine(false);
        note.setMinLines(2);
        TextView status = text("", 15);
        Button save = primaryButton("Créer l’intervention", () -> {});
        OmtekApi.Session current = session;
        save.setOnClickListener(new android.view.View.OnClickListener() {
            private String lastSubject;
            private String lastNote;
            private String key;

            @Override public void onClick(android.view.View view) {
                String subject = title.getText().toString().trim();
                String noteText = note.getText().toString().trim();
                if (subject.isEmpty()) {
                    title.setError("Saisis un objet.");
                    return;
                }
                if (!subject.equals(lastSubject) || !noteText.equals(lastNote)) {
                    lastSubject = subject;
                    lastNote = noteText;
                    key = UUID.randomUUID().toString();
                }
                String operationKey = key;
                save.setEnabled(false);
                title.setEnabled(false);
                note.setEnabled(false);
                status.setText("Enregistrement…");
                run(() -> current.createIntervention(siteId, subject, noteText, operationKey), created -> {
                    job(created.optLong("id"), previous);
                }, error -> {
                    if (resetExpiredSession(error)) {
                        return;
                    }
                    save.setEnabled(true);
                    title.setEnabled(true);
                    note.setEnabled(true);
                    status.setText(message(error));
                });
            }
        });
    }

    private void job(long id, Runnable previous) {
        screen("Intervention", previous);
        OmtekApi.Session current = session;
        load(() -> current.detail("/interventions/" + id), job -> {
            text(value(job, "title"), 22);
            text(jobStatus(value(job, "statut")), 16);
            JSONObject site = job.optJSONObject("site");
            if (site != null) {
                line(site, "nom", "Site");
            }
            JSONObject printer = job.optJSONObject("imprimante");
            if (printer != null) {
                line(printer, "modele", "Imprimante");
                line(printer, "numeroSerie", "N° de série");
            }
            line(job, "description", "Description");
            line(job, "notesTech", "Note terrain");
        }, () -> job(id, previous));
    }

    private void stock(int page) {
        screen("Stock général", this::home);
        button("Entrée de stock", () -> stockMove(1));
        button("Sortie de stock", () -> stockMove(-1));
        OmtekApi.Session current = session;
        load(() -> current.detail("/stocks?location=general&page=" + page + "&limit=30"), result -> {
            JSONArray rows = result.optJSONArray("data");
            JSONObject pagination = result.optJSONObject("pagination");
            if (pagination != null && pagination.optInt("totalPages") > 1) {
                text("Page " + page + " sur " + pagination.optInt("totalPages"), 15);
            }
            if (page > 1) {
                button("Page précédente", () -> stock(page - 1));
            }
            if (rows == null || rows.length() == 0) {
                text(page == 1 ? "Aucun article dans le stock général." : "Aucun article sur cette page.", 16);
                return;
            }
            each(rows, part -> {
                int balance = part.optInt("quantiteStockGeneral");
                text(value(part, "reference") + " · " + value(part, "libelle"), 18);
                text("Solde " + balance + (balance < 0 ? " · Stock à régulariser" : ""), 16);
            });
            if (pagination != null && page < pagination.optInt("totalPages")) {
                button("Page suivante", () -> stock(page + 1));
            }
        }, () -> stock(page));
    }

    private void stockMove(int direction) {
        screen(direction > 0 ? "Entrée de stock" : "Sortie de stock", () -> stock(1));
        stockDirection = direction;
        text("Stock général", 18);
        primaryButton("Scan rapide", this::scanBasket);
        button("Scanner un code EDP ou QR", this::scanStockCode);
        if (!basket.isEmpty() && basketDirection == direction) {
            button("Reprendre le panier", () -> showBasket(direction));
        }
        button("Photographier l’étiquette", this::captureStockLabel);
        button("Choisir une photo", () -> {
            startStockScan();
            Intent picker = new Intent(Intent.ACTION_GET_CONTENT).setType("image/*")
                    .addCategory(Intent.CATEGORY_OPENABLE);
            startActivityForResult(picker, OPEN_LABEL);
        });

        stockSearch = field("Référence ou nom de la pièce", InputType.TYPE_CLASS_TEXT);
        button("Rechercher dans le catalogue", () -> searchStockPart(direction, null));
        stockResults = new LinearLayout(this);
        stockResults.setOrientation(LinearLayout.VERTICAL);
        content.addView(stockResults);
    }

    private void addBasketCodes(int direction, ArrayList<String> codes) {
        basketDirection = direction;
        basketUser = session.user().optLong("id");
        basketPort = getPreferences(MODE_PRIVATE).getInt("apiPort", 8000);
        LinkedHashMap<String, BasketLine> byCode = new LinkedHashMap<>();
        for (BasketLine line : basket) {
            if (!line.attempted) {
                byCode.put(line.code, line);
            }
        }
        for (String code : codes) {
            BasketLine line = byCode.get(code);
            if (line == null) {
                line = new BasketLine(code, 0, UUID.randomUUID().toString());
                byCode.put(code, line);
                basket.add(line);
            }
            line.quantity++;
        }
        resolveBasket(direction);
    }

    private void resolveBasket(int direction) {
        renderBasketScreen(direction);
        TextView status = text("Recherche des pièces dans le catalogue…", 16);
        OmtekApi.Session current = session;
        ArrayList<BasketLine> pending = new ArrayList<>();
        for (BasketLine line : basket) {
            if (line.matches == null) {
                pending.add(line);
            }
        }
        run(() -> {
            ArrayList<JSONArray> matches = new ArrayList<>();
            for (BasketLine line : pending) {
                JSONArray candidates = StockLabelReader.fromCode(line.code).candidates();
                matches.add(candidates.length() == 0 ? new JSONArray() : current.matchLabel(candidates));
            }
            return matches;
        }, matches -> {
            for (int index = 0; index < matches.size(); index++) {
                BasketLine line = pending.get(index);
                line.matches = matches.get(index);
                if (line.matches.length() == 1) {
                    line.part = line.matches.optJSONObject(0);
                }
            }
            showBasket(direction);
        }, error -> {
            if (!resetExpiredSession(error)) {
                status.setText(message(error));
                button("Réessayer la recherche", () -> resolveBasket(direction));
                button("Voir le panier", () -> showBasket(direction));
            }
        });
    }

    private void renderBasketScreen(int direction) {
        screen(direction > 0 ? "Panier · Entrée" : "Panier · Sortie", () -> {
            if (!submittingBasket) {
                stockMove(direction);
            }
        });
        stockDirection = direction;
        basketVisible = true;
    }

    private void showBasket(int direction) {
        renderBasketScreen(direction);
        button("Continuer à scanner", this::scanBasket);
        if (basket.isEmpty()) {
            text("Le panier est vide.", 16);
            return;
        }

        ArrayList<EditText> quantities = new ArrayList<>();
        boolean ready = true;
        boolean unresolved = false;
        for (BasketLine line : basket) {
            text(line.part == null ? line.code : partLabel(line.part), 18);
            if (line.part == null) {
                ready = false;
                if (line.matches == null) {
                    unresolved = true;
                    text("Référence à rechercher", 15);
                } else if (line.matches.length() == 0) {
                    text("Référence inconnue. Utilise le scan individuel pour la traiter.", 15);
                    button("Rechercher dans le catalogue", () -> findBasketPart(direction, line));
                } else {
                    button("Choisir la pièce", () -> chooseBasketPart(direction, line, line.matches));
                }
            }
            EditText quantity = field("Quantité", InputType.TYPE_CLASS_NUMBER);
            quantity.setText(Integer.toString(line.quantity));
            quantity.setEnabled(!line.attempted);
            quantity.addTextChangedListener(new TextWatcher() {
                @Override public void beforeTextChanged(CharSequence value, int start, int count, int after) {}
                @Override public void onTextChanged(CharSequence value, int start, int before, int count) {
                    try {
                        int edited = Integer.parseInt(value.toString());
                        if (edited > 0) {
                            line.quantity = edited;
                        }
                    } catch (NumberFormatException ignored) {
                        // The form validates the final edit before sending.
                    }
                }
                @Override public void afterTextChanged(Editable value) {}
            });
            quantities.add(quantity);
            if (line.attempted) {
                text("Envoi à vérifier. Réessaie pour obtenir le résultat sans doubler le mouvement.", 14);
            } else {
                button("Retirer", () -> {
                    basket.remove(line);
                    showBasket(direction);
                });
            }
        }
        if (unresolved) {
            button("Rechercher les références en attente", () -> resolveBasket(direction));
        }
        Button submit = primaryButton("Enregistrer le panier", () -> {});
        submit.setEnabled(ready);
        submit.setOnClickListener(view -> {
            for (int index = 0; index < basket.size(); index++) {
                EditText quantity = quantities.get(index);
                try {
                    int count = Integer.parseInt(quantity.getText().toString());
                    if (count < 1) {
                        throw new NumberFormatException();
                    }
                    basket.get(index).quantity = count;
                } catch (NumberFormatException invalid) {
                    quantity.setError("Saisis une quantité entière positive.");
                    return;
                }
            }
            renderBasketScreen(direction);
            submittingBasket = true;
            submitBasketLine(direction, text("Enregistrement des mouvements…", 16));
        });
    }

    private void findBasketPart(int direction, BasketLine line) {
        EditText query = new EditText(this);
        query.setSingleLine(true);
        query.setText(line.code);
        new AlertDialog.Builder(this).setTitle("Rechercher la pièce")
                .setView(query).setNegativeButton("Annuler", null)
                .setPositiveButton("Rechercher", (dialog, which) -> {
                    String term = query.getText().toString().trim();
                    if (term.isEmpty()) {
                        return;
                    }
                    OmtekApi.Session current = session;
                    run(() -> current.list("/pieces?limit=30&q=" + Uri.encode(term)),
                            matches -> chooseBasketPart(direction, line, matches), error -> {
                        if (!resetExpiredSession(error)) {
                            Toast.makeText(this, message(error), Toast.LENGTH_LONG).show();
                        }
                    });
                }).show();
    }

    private void chooseBasketPart(int direction, BasketLine line, JSONArray choices) {
        if (choices.length() == 0) {
            Toast.makeText(this, "Aucune pièce trouvée.", Toast.LENGTH_SHORT).show();
            return;
        }
        String[] names = new String[choices.length()];
        for (int index = 0; index < names.length; index++) {
            names[index] = partLabel(choices.optJSONObject(index));
        }
        new AlertDialog.Builder(this).setTitle("Choisir la pièce").setItems(names, (dialog, index) -> {
            line.part = choices.optJSONObject(index);
            showBasket(direction);
        }).setNegativeButton("Annuler", null).show();
    }

    private void submitBasketLine(int direction, TextView status) {
        if (basket.isEmpty()) {
            submittingBasket = false;
            stock(1);
            Toast.makeText(this, "Panier enregistré.", Toast.LENGTH_LONG).show();
            return;
        }
        BasketLine line = basket.get(0);
        line.attempted = true;
        OmtekApi.Session current = session;
        run(() -> current.moveGeneralStock(line.part.optLong("id"), direction * line.quantity, line.key),
                result -> {
            basket.remove(0);
            submitBasketLine(direction, status);
        }, error -> {
            submittingBasket = false;
            if (error instanceof OmtekApi.HttpError http && http.status >= 400 && http.status < 500) {
                line.attempted = false;
            }
            if (!resetExpiredSession(error)) {
                showBasket(direction);
                text("Les mouvements confirmés ont été retirés du panier. " + message(error), 16);
            }
        });
    }

    private void searchStockPart(int direction, StockLabelReader.Reading reading) {
        String query = stockSearch.getText().toString().trim();
        if (query.isEmpty()) {
            stockSearch.setError("Saisis une référence ou un nom.");
            return;
        }
        clearStockResults();
        TextView status = stockResultStatus("Recherche…");
        OmtekApi.Session current = session;
        run(() -> reading == null ? current.list("/pieces?limit=30&q=" + Uri.encode(query))
                : current.matchLabel(new JSONArray(java.util.Collections.singletonList(query))), matches -> {
            stockResults.removeView(status);
            showPartChoices(direction, matches, reading);
        }, error -> {
            if (!resetExpiredSession(error)) {
                status.setText(message(error));
                showReadingAction(direction, reading);
            }
        });
    }

    private void clearStockResults() {
        screenVersion++;
        stockResults.removeAllViews();
    }

    private void startStockScan() {
        clearStockResults();
        stockSearch.setText("");
    }

    private TextView stockResultStatus(String message) {
        TextView status = label(message, 16);
        stockResults.addView(status);
        return status;
    }

    private void scanBasket() {
        if (!basket.isEmpty() && basketDirection != stockDirection) {
            Toast.makeText(this, "Termine le panier de l’autre mouvement avant d’en ouvrir un.", Toast.LENGTH_LONG).show();
            return;
        }
        if (checkSelfPermission(Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(new String[]{Manifest.permission.CAMERA}, RAPID_PERMISSION);
            return;
        }
        if (!basketVisible) {
            startStockScan();
        }
        Intent intent = new Intent(this, StockCodeActivity.class).putExtra(StockCodeActivity.RAPID, true);
        startActivityForResult(intent, SCAN_BASKET);
    }

    private void scanStockCode() {
        startStockScan();
        if (checkSelfPermission(Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(new String[]{Manifest.permission.CAMERA}, CODE_PERMISSION);
            return;
        }
        startActivityForResult(new Intent(this, StockCodeActivity.class), SCAN_CODE);
    }

    private void captureStockLabel() {
        startStockScan();
        if (checkSelfPermission(Manifest.permission.CAMERA) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(new String[]{Manifest.permission.CAMERA}, LABEL_PERMISSION);
            return;
        }
        try {
            File directory = new File(getCacheDir(), "stock-labels");
            if (!directory.isDirectory() && !directory.mkdirs()) {
                throw new IOException("Dossier photo indisponible");
            }
            File photo = File.createTempFile("label-", ".jpg", directory);
            labelPhotoName = photo.getName();
            Uri uri = photoUri(photo);
            Intent capture = new Intent(MediaStore.ACTION_IMAGE_CAPTURE)
                    .putExtra(MediaStore.EXTRA_OUTPUT, uri)
                    .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION | Intent.FLAG_GRANT_WRITE_URI_PERMISSION);
            capture.setClipData(ClipData.newRawUri("Étiquette", uri));
            startActivityForResult(capture, CAPTURE_LABEL);
        } catch (IOException | android.content.ActivityNotFoundException error) {
            removeLabelPhoto();
            Toast.makeText(this, "Appareil photo indisponible. Choisis une photo existante.", Toast.LENGTH_LONG).show();
        }
    }

    @Override public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] grants) {
        super.onRequestPermissionsResult(requestCode, permissions, grants);
        if ((requestCode == LABEL_PERMISSION || requestCode == CODE_PERMISSION || requestCode == RAPID_PERMISSION) && stockDirection != 0) {
            if (grants.length > 0 && grants[0] == PackageManager.PERMISSION_GRANTED) {
                if (requestCode == RAPID_PERMISSION) {
                    scanBasket();
                } else if (requestCode == CODE_PERMISSION) {
                    scanStockCode();
                } else {
                    captureStockLabel();
                }
            } else {
                Toast.makeText(this, "Tu peux choisir une photo ou rechercher la pièce.", Toast.LENGTH_LONG).show();
            }
        }
    }

    @Override protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode == SCAN_BASKET) {
            if (stockDirection != 0 && resultCode == RESULT_OK && data != null) {
                ArrayList<String> codes = data.getStringArrayListExtra(StockCodeActivity.SCANNED_CODES);
                if (codes != null && !codes.isEmpty()) {
                    addBasketCodes(stockDirection, codes);
                }
            }
            return;
        }
        if (requestCode == SCAN_CODE) {
            if (stockDirection != 0 && resultCode == RESULT_OK && data != null) {
                String code = data.getStringExtra(StockCodeActivity.SCANNED_CODE);
                if (code != null && !code.trim().isEmpty()) {
                    matchStockLabel(stockDirection, StockLabelReader.fromCode(code), stockResultStatus(""));
                }
            }
            return;
        }
        if (requestCode != OPEN_LABEL && requestCode != CAPTURE_LABEL) {
            return;
        }
        File photo = requestCode == CAPTURE_LABEL && labelPhotoName != null
                ? new File(new File(getCacheDir(), "stock-labels"), labelPhotoName) : null;
        labelPhotoName = null;
        if (resultCode != RESULT_OK || stockDirection == 0) {
            if (photo != null) {
                photo.delete();
            }
            return;
        }
        Uri uri = photo == null ? (data == null ? null : data.getData()) : photoUri(photo);
        if (uri != null) {
            readLabel(uri, photo);
        }
    }

    private Uri photoUri(File photo) {
        return FileProvider.getUriForFile(this, getPackageName() + ".stock-labels", photo);
    }

    private void removeLabelPhoto() {
        if (labelPhotoName != null) {
            new File(new File(getCacheDir(), "stock-labels"), labelPhotoName).delete();
            labelPhotoName = null;
        }
    }

    private void readLabel(Uri uri, File photo) {
        int direction = stockDirection;
        TextView status = stockResultStatus("Lecture de l’étiquette…");
        run(() -> {
            try {
                return StockLabelReader.read(getApplicationContext(), uri);
            } finally {
                if (photo != null) {
                    photo.delete();
                }
            }
        }, reading -> matchStockLabel(direction, reading, status),
                error -> status.setText("La photo n’a pas pu être lue. Reprends-la ou recherche la pièce."));
    }

    private void matchStockLabel(int direction, StockLabelReader.Reading reading, TextView status) {
        OmtekApi.Session current = session;
        status.setText("Recherche des références lues…");
        run(() -> reading.candidates().length() == 0 ? new JSONArray()
                : current.matchLabel(reading.candidates()), matches -> {
            stockResults.removeView(status);
            showPartChoices(direction, matches, reading);
        }, error -> {
            if (!resetExpiredSession(error)) {
                status.setText(message(error));
                showReadingAction(direction, reading);
            }
        });
    }

    private void showPartChoices(int direction, JSONArray matches, StockLabelReader.Reading reading) {
        stockResults.removeAllViews();
        if (matches.length() == 0) {
            stockResultStatus("Aucune correspondance dans le catalogue.");
            String reference = stockSearch.getText().toString().trim();
            if (direction > 0 && !reference.isEmpty()) {
                stockResults.addView(actionButton("Créer la pièce et préparer son entrée",
                        () -> createStockPiece(reference, reading)));
            }
        } else {
            stockResultStatus("Choisir la pièce");
            each(matches, part -> stockResults.addView(actionButton(partLabel(part),
                    () -> confirmStockMove(direction, part, reading))));
        }
        showReadingAction(direction, reading);
    }

    private void showReadingAction(int direction, StockLabelReader.Reading reading) {
        if (reading != null) {
            stockResults.addView(actionButton("Voir les données lues", () -> showLabelReading(direction, reading)));
        }
    }

    private void showLabelReading(int direction, StockLabelReader.Reading reading) {
        String[] values = new String[reading.candidates().length()];
        for (int index = 0; index < values.length; index++) {
            values[index] = reading.candidates().optString(index);
        }
        AlertDialog.Builder dialog = new AlertDialog.Builder(this).setTitle("Données lues")
                .setNegativeButton("Fermer", null)
                .setNeutralButton("Texte et codes", (view, which) -> new AlertDialog.Builder(this)
                        .setTitle("Texte et codes lus")
                        .setMessage(labelDetails(reading))
                        .setPositiveButton("Retour", (details, item) -> showLabelReading(direction, reading))
                        .show());
        if (values.length == 0) {
            dialog.setMessage("Aucune référence sélectionnable.");
        } else {
            dialog.setItems(values, (view, which) -> {
                stockSearch.setText(values[which]);
                searchStockPart(direction, reading);
            });
        }
        dialog.show();
    }

    private static String labelDetails(StockLabelReader.Reading reading) {
        String codes = String.join("\n", reading.codes());
        return "Texte\n" + (reading.text().isEmpty() ? "Aucun texte reconnu" : reading.text())
                + "\n\nCodes\n" + (codes.isEmpty() ? "Aucun code reconnu" : codes);
    }

    private static String partLabel(JSONObject part) {
        String alias = value(part, "refBis");
        return value(part, "reference") + " · " + value(part, "libelle")
                + (alias.isEmpty() ? "" : "\nRéf. bis · " + alias);
    }

    private void createStockPiece(String selectedReference, StockLabelReader.Reading reading) {
        screen("Nouvelle pièce", () -> stockMove(1));
        EditText reference = field("Référence", InputType.TYPE_CLASS_TEXT);
        reference.setFilters(new InputFilter[]{new InputFilter.LengthFilter(80)});
        reference.setText(selectedReference);
        EditText alias = field("Réf. bis (facultative)", InputType.TYPE_CLASS_TEXT);
        alias.setFilters(new InputFilter[]{new InputFilter.LengthFilter(80)});
        EditText name = field("Libellé", InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_CAP_SENTENCES);
        name.setFilters(new InputFilter[]{new InputFilter.LengthFilter(255)});
        String[] categories = {"AUTRE", "TONER", "TAMBOUR", "PCDU", "FUSER", "BAC_RECUP",
                "COURROIE", "ROULEAU", "KIT_MAINTENANCE"};
        String[] labels = {"Autre", "Toner", "Tambour", "PCDU", "Unité de fusion", "Bac récupération",
                "Courroie", "Rouleau", "Kit maintenance"};
        text("Catégorie", 16);
        android.widget.Spinner category = new android.widget.Spinner(this);
        var adapter = new android.widget.ArrayAdapter<>(this, android.R.layout.simple_spinner_item, labels);
        adapter.setDropDownViewResource(android.R.layout.simple_spinner_dropdown_item);
        category.setAdapter(adapter);
        content.addView(category);
        if (reading != null) {
            button("Texte et codes lus", () -> new AlertDialog.Builder(this)
                    .setTitle("Texte et codes lus").setMessage(labelDetails(reading))
                    .setPositiveButton("Fermer", null).show());
        }

        TextView status = text("", 15);
        Button create = primaryButton("Créer et continuer", () -> {});
        OmtekApi.Session current = session;
        create.setOnClickListener(view -> {
            String ref = reference.getText().toString().trim();
            String label = name.getText().toString().trim();
            if (ref.isEmpty()) {
                reference.setError("Saisis une référence.");
                return;
            }
            if (label.isEmpty()) {
                name.setError("Saisis un libellé.");
                return;
            }
            String refBis = alias.getText().toString().trim();
            String chosenCategory = categories[category.getSelectedItemPosition()];
            create.setEnabled(false);
            status.setText("Création de la pièce…");
            run(() -> current.createPiece(ref, refBis, label, chosenCategory),
                    part -> confirmStockMove(1, part, reading), error -> {
                if (resetExpiredSession(error)) {
                    return;
                }
                create.setEnabled(true);
                if (error instanceof OmtekApi.HttpError http && http.status == 409) {
                    stockMove(1);
                    stockSearch.setText(ref);
                    searchStockPart(1, reading);
                } else if (error instanceof OmtekApi.HttpError http && http.status == 403) {
                    status.setText("Le droit Pièces et stocks globaux est nécessaire pour créer cette pièce.");
                } else {
                    status.setText(message(error));
                }
            });
        });
    }

    private void confirmStockMove(int direction, JSONObject part, StockLabelReader.Reading reading) {
        screen(direction > 0 ? "Confirmer l’entrée" : "Confirmer la sortie", () -> {
            if (!savingStock) {
                stockMove(direction);
            }
        });
        text("Stock général", 16);
        text(partLabel(part), 20);
        if (reading != null) {
            button("Texte et codes lus", () -> new AlertDialog.Builder(this)
                    .setTitle("Texte et codes lus").setMessage(labelDetails(reading))
                    .setPositiveButton("Fermer", null).show());
        }
        EditText quantity = field("Quantité", InputType.TYPE_CLASS_NUMBER);
        String suggestedQuantity = direction > 0 && reading != null ? reading.packageQuantity() : "";
        quantity.setText(suggestedQuantity.isEmpty() ? "1" : suggestedQuantity);
        if (!suggestedQuantity.isEmpty()) {
            text("Quantité proposée d’après l’étiquette. Vérifie-la avant de confirmer.", 14);
        }
        TextView status = text("", 16);
        Button save = primaryButton("Confirmer le mouvement", () -> {});
        OmtekApi.Session current = session;
        save.setOnClickListener(new android.view.View.OnClickListener() {
            private int attemptedQuantity;
            private String key;

            @Override public void onClick(android.view.View view) {
                int count;
                try {
                    count = Integer.parseInt(quantity.getText().toString());
                    if (count < 1) {
                        throw new NumberFormatException();
                    }
                } catch (NumberFormatException invalid) {
                    quantity.setError("Saisis une quantité entière positive.");
                    return;
                }
                if (count != attemptedQuantity) {
                    attemptedQuantity = count;
                    key = UUID.randomUUID().toString();
                }
                String operationKey = key;
                savingStock = true;
                save.setEnabled(false);
                quantity.setEnabled(false);
                status.setText("Enregistrement…");
                run(() -> current.moveGeneralStock(part.optLong("id"), direction * count, operationKey), result -> {
                    savingStock = false;
                    JSONObject stock = result.optJSONObject("stock");
                    String balance = stock == null ? "" : " · Solde " + stock.optInt("quantite");
                    String notice = result.optBoolean("stockNeedsReconciliation") ? " · Stock à régulariser" : "";
                    stock(1);
                    Toast.makeText(ConnectedActivity.this, "Mouvement enregistré" + balance + notice,
                            Toast.LENGTH_LONG).show();
                }, error -> {
                    savingStock = false;
                    if (!resetExpiredSession(error)) {
                        save.setEnabled(true);
                        quantity.setEnabled(true);
                        status.setText(message(error));
                    }
                });
            }
        });
    }

    private <T> void load(Callable<T> request, Consumer<T> success, Runnable refresh) {
        TextView status = text("Chargement…", 16);
        run(request, data -> {
            content.removeView(status);
            button("Actualiser", refresh);
            success.accept(data);
        }, error -> {
            if (resetExpiredSession(error)) {
                return;
            }
            status.setText(message(error));
            button("Réessayer", refresh);
        });
    }

    private <T> void run(Callable<T> request, Consumer<T> success, Consumer<Exception> failure) {
        int requestVersion = screenVersion;
        network.execute(() -> {
            try {
                T result = request.call();
                runOnUiThread(() -> {
                    if (!isDestroyed() && !isFinishing() && screenVersion == requestVersion) {
                        success.accept(result);
                    }
                });
            } catch (Exception error) {
                runOnUiThread(() -> {
                    if (!isDestroyed() && !isFinishing() && screenVersion == requestVersion) {
                        failure.accept(error);
                    }
                });
            }
        });
    }

    private boolean resetExpiredSession(Exception error) {
        if (error instanceof OmtekApi.HttpError http && http.status == 401) {
            session = null;
            login("Session terminée. Reconnecte-toi.");
            return true;
        }
        return false;
    }

    private static String message(Exception error) {
        if (error instanceof OmtekApi.HttpError http) {
            return switch (http.status) {
                case 403 -> "Accès refusé par OMtek.";
                case 404 -> "Ressource introuvable ou inaccessible.";
                default -> "L’API OMtek a renvoyé une erreur (" + http.status + ").";
            };
        }
        if (error instanceof IOException) {
            return "API locale inaccessible. Vérifie le câble USB, le port et la redirection ADB.";
        }
        return "La réponse de l’API OMtek est illisible.";
    }

    private static void each(JSONArray rows, Consumer<JSONObject> render) {
        for (int index = 0; index < rows.length(); index++) {
            JSONObject row = rows.optJSONObject(index);
            if (row != null) {
                render.accept(row);
            }
        }
    }

    private static String value(JSONObject data, String key) {
        return data.isNull(key) ? "" : data.optString(key);
    }

    private static String jobStatus(String status) {
        return switch (status) {
            case "A_FAIRE" -> "À faire";
            case "EN_COURS" -> "En cours";
            case "TERMINEE" -> "Terminée";
            case "ANNULEE" -> "Annulée";
            default -> status;
        };
    }

    private void line(JSONObject data, String key, String label) {
        String detail = value(data, key);
        if (!detail.isEmpty()) {
            text(label + " · " + detail, 16);
        }
    }

    private void screen(String title, Runnable previous) {
        screen(title, previous, false);
    }

    private void screen(String title, Runnable previous, boolean panel) {
        screenVersion++;
        stockDirection = 0;
        basketVisible = false;
        back = previous;
        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(getColor(R.color.omtek_background));

        LinearLayout brand = new LinearLayout(this);
        brand.setGravity(Gravity.CENTER_VERTICAL);
        brand.setPadding(dp(20), dp(12), dp(20), dp(12));
        brand.setBackgroundColor(getColor(R.color.omtek_panel));
        ImageView mark = new ImageView(this);
        mark.setImageResource(R.drawable.omtek_icon);
        brand.addView(mark, new LinearLayout.LayoutParams(dp(32), dp(32)));
        TextView wordmark = label("OMtek", 19);
        wordmark.setTypeface(null, Typeface.BOLD);
        wordmark.setPadding(dp(12), 0, 0, 0);
        brand.addView(wordmark);
        root.addView(brand);

        ScrollView scroll = new ScrollView(this);
        scroll.setClipToPadding(false);
        scroll.setPadding(dp(20), dp(18), dp(20), dp(22));
        root.addView(scroll, new LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT, 0, 1));
        content = new LinearLayout(this);
        content.setOrientation(LinearLayout.VERTICAL);
        if (panel) {
            content.setPadding(dp(16), dp(14), dp(16), dp(16));
            content.setBackground(surface(R.color.omtek_panel, R.color.omtek_border, 16));
        }
        scroll.addView(content);
        root.setOnApplyWindowInsetsListener((view, insets) -> {
            view.setPadding(insets.getSystemWindowInsetLeft(), insets.getSystemWindowInsetTop(),
                    insets.getSystemWindowInsetRight(), insets.getSystemWindowInsetBottom());
            return insets;
        });
        setContentView(root);
        if (previous != null) {
            Button returnButton = button("‹ Retour", previous);
            returnButton.getLayoutParams().width = LinearLayout.LayoutParams.WRAP_CONTENT;
        }
        text(title, 30).setTypeface(null, Typeface.BOLD);
    }

    private int dp(int value) {
        return Math.round(value * getResources().getDisplayMetrics().density);
    }

    private GradientDrawable surface(int fill, int border, int radius) {
        GradientDrawable shape = new GradientDrawable();
        shape.setColor(getColor(fill));
        shape.setCornerRadius(dp(radius));
        shape.setStroke(dp(1), getColor(border));
        return shape;
    }

    private EditText field(String hint, int inputType) {
        EditText field = new EditText(this);
        field.setHint(hint);
        field.setSingleLine(true);
        field.setInputType(inputType);
        field.setSaveEnabled(false);
        field.setTextColor(getColor(R.color.omtek_text));
        field.setHintTextColor(getColor(R.color.omtek_muted));
        field.setTextSize(16);
        field.setMinHeight(dp(52));
        field.setPadding(dp(13), dp(10), dp(13), dp(10));
        StateListDrawable background = new StateListDrawable();
        background.addState(new int[]{android.R.attr.state_focused},
                surface(R.color.omtek_field, R.color.omtek_accent, 8));
        background.addState(new int[]{}, surface(R.color.omtek_field, R.color.omtek_border, 8));
        field.setBackground(background);
        attachRow(field);
        return field;
    }

    private TextView text(String label, int size) {
        TextView view = label(label, size);
        content.addView(view);
        return view;
    }

    private TextView label(String label, int size) {
        TextView view = new TextView(this);
        view.setText(label);
        view.setTextSize(size);
        view.setTextColor(getColor(size <= 16 ? R.color.omtek_muted : R.color.omtek_text));
        view.setPadding(0, dp(7), 0, dp(7));
        return view;
    }

    private void attachRow(android.view.View view) {
        LinearLayout.LayoutParams params = new LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT, LinearLayout.LayoutParams.WRAP_CONTENT);
        params.bottomMargin = dp(8);
        content.addView(view, params);
    }

    private void navigationCard(String title, String detail, Runnable action) {
        LinearLayout card = new LinearLayout(this);
        card.setOrientation(LinearLayout.VERTICAL);
        card.setPadding(dp(14), dp(7), dp(14), dp(7));
        card.setBackground(new RippleDrawable(ColorStateList.valueOf(getColor(R.color.omtek_ripple)),
                surface(R.color.omtek_background, R.color.omtek_border, 12), null));
        TextView heading = label(title, 18);
        heading.setTextColor(getColor(R.color.omtek_accent));
        heading.setTypeface(null, Typeface.BOLD);
        card.addView(heading);
        card.addView(label(detail, 14));
        card.setFocusable(true);
        card.setContentDescription(title + ". " + detail);
        card.setOnClickListener(clicked -> action.run());
        attachRow(card);
    }

    private Button primaryButton(String label, Runnable action) {
        Button view = button(label, action);
        styleButton(view, true);
        return view;
    }

    private Button button(String label, Runnable action) {
        Button view = actionButton(label, action);
        attachRow(view);
        return view;
    }

    private Button actionButton(String label, Runnable action) {
        Button view = new Button(this);
        view.setAllCaps(false);
        view.setText(label);
        view.setTextSize(15);
        view.setTypeface(null, Typeface.BOLD);
        view.setMinHeight(dp(48));
        view.setPadding(dp(13), dp(8), dp(13), dp(8));
        view.setOnClickListener(clicked -> action.run());
        styleButton(view, false);
        return view;
    }

    private void styleButton(Button button, boolean primary) {
        int fill = primary ? R.color.omtek_accent : R.color.omtek_panel;
        int border = primary ? R.color.omtek_accent : R.color.omtek_border;
        int color = primary ? R.color.omtek_accent_text : R.color.omtek_text;
        StateListDrawable states = new StateListDrawable();
        states.addState(new int[]{-android.R.attr.state_enabled},
                surface(R.color.omtek_panel, R.color.omtek_border, 8));
        states.addState(new int[]{}, surface(fill, border, 8));
        button.setBackground(new RippleDrawable(ColorStateList.valueOf(getColor(R.color.omtek_ripple)),
                states, null));
        button.setTextColor(new ColorStateList(new int[][]{{-android.R.attr.state_enabled}, {}},
                new int[]{getColor(R.color.omtek_muted), getColor(color)}));
    }
}
