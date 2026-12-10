package fr.omtek.mobile;

import android.app.Activity;
import android.content.Intent;
import android.os.Bundle;
import android.view.Gravity;
import android.widget.Button;
import android.widget.LinearLayout;

import com.google.zxing.BarcodeFormat;
import com.google.zxing.DecodeHintType;
import com.journeyapps.barcodescanner.BarcodeResult;
import com.journeyapps.barcodescanner.DecoratedBarcodeView;
import com.journeyapps.barcodescanner.DefaultDecoderFactory;

import java.util.ArrayList;
import java.util.Arrays;
import java.util.Collections;

public final class StockCodeActivity extends Activity {
    static final String SCANNED_CODE = "scannedCode";
    private DecoratedBarcodeView scanner;
    static final String RAPID = "rapid";
    static final String SCANNED_CODES = "scannedCodes";
    private ArrayList<String> codes;
    private Button trigger;
    private Button basket;
    private boolean rapid;
    private boolean armed;
    private boolean finished;
    private final Runnable scanTimeout = () -> disarm("Code illisible. Rapproche le viseur et réessaie.");
    private boolean torch;

    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        rapid = getIntent().getBooleanExtra(RAPID, false);
        codes = state == null ? new ArrayList<>() : state.getStringArrayList(SCANNED_CODES);
        LinearLayout layout = new LinearLayout(this);
        layout.setOrientation(LinearLayout.VERTICAL);
        layout.setGravity(Gravity.CENTER_HORIZONTAL);
        layout.setOnApplyWindowInsetsListener((view, insets) -> {
            view.setPadding(insets.getSystemWindowInsetLeft(), insets.getSystemWindowInsetTop(),
                    insets.getSystemWindowInsetRight(), insets.getSystemWindowInsetBottom());
            return insets;
        });

        scanner = new DecoratedBarcodeView(this);
        float density = getResources().getDisplayMetrics().density;
        scanner.getBarcodeView().setFramingRectSize(new com.journeyapps.barcodescanner.Size(
                Math.round(300 * density), Math.round(120 * density)));
        scanner.setStatusText("Vise le code-barres EDP, sous le numéro de référence, ou le QR code.");
        scanner.getBarcodeView().setDecoderFactory(new DefaultDecoderFactory(Arrays.asList(
                BarcodeFormat.CODE_39, BarcodeFormat.CODE_128, BarcodeFormat.CODE_93,
                BarcodeFormat.EAN_13, BarcodeFormat.EAN_8, BarcodeFormat.UPC_A,
                BarcodeFormat.ITF, BarcodeFormat.QR_CODE),
                Collections.singletonMap(DecodeHintType.TRY_HARDER, Boolean.TRUE), null, 0));
        layout.addView(scanner, new LinearLayout.LayoutParams(
                LinearLayout.LayoutParams.MATCH_PARENT, 0, 1));

        trigger = new Button(this);
        trigger.setText("Scanner");
        trigger.setEnabled(codes.size() < 60);
        trigger.setOnClickListener(view -> {
            armed = true;
            trigger.setEnabled(false);
            scanner.setStatusText("Lecture du code dans le cadre…");
            scanner.decodeContinuous(this::handleScan);
            scanner.postDelayed(scanTimeout, 2200);
        });
        layout.addView(trigger);
        if (rapid) {
            basket = new Button(this);
            basket.setText("Panier (" + codes.size() + ")");
            basket.setEnabled(!codes.isEmpty());
            basket.setOnClickListener(view -> finishBatch());
            layout.addView(basket);
        }

        Button light = new Button(this);
        light.setText("Lampe");
        light.setOnClickListener(view -> {
            torch = !torch;
            if (torch) {
                scanner.setTorchOn();
            } else {
                scanner.setTorchOff();
            }
        });
        layout.addView(light);
        Button cancel = new Button(this);
        cancel.setText(rapid ? "Retour" : "Annuler");
        cancel.setOnClickListener(view -> finishBatch());
        layout.addView(cancel);
        setContentView(layout);
    }

    private void handleScan(BarcodeResult result) {
        String code = result.getText();
        if (!armed || finished || code == null || code.trim().isEmpty()) {
            return;
        }
        if (result.getBarcodeFormat() != BarcodeFormat.QR_CODE && code.trim().matches("[0-9]{1,4}")) {
            scanner.setStatusText("Quantité ignorée. Vise la référence EDP.");
            return;
        }
        disarm("Code lu. Vise le suivant ou ouvre le panier.");
        if (!rapid) {
            finished = true;
            setResult(RESULT_OK, new Intent().putExtra(SCANNED_CODE, code));
            finish();
            return;
        }
        codes.add(code);
        basket.setText("Panier (" + codes.size() + ")");
        basket.setEnabled(true);
        trigger.setEnabled(codes.size() < 60);
    }

    private void disarm(String status) {
        armed = false;
        scanner.removeCallbacks(scanTimeout);
        scanner.getBarcodeView().stopDecoding();
        scanner.setStatusText(status);
        trigger.setEnabled(codes.size() < 60);
    }

    private void finishBatch() {
        if (rapid && !codes.isEmpty()) {
            setResult(RESULT_OK, new Intent().putStringArrayListExtra(SCANNED_CODES, codes));
        }
        finish();
    }

    @SuppressWarnings("deprecation")
    @Override public void onBackPressed() {
        finishBatch();
    }

    @Override protected void onSaveInstanceState(Bundle state) {
        super.onSaveInstanceState(state);
        state.putStringArrayList(SCANNED_CODES, codes);
    }

    @Override protected void onResume() {
        super.onResume();
        scanner.resume();
    }

    @Override protected void onPause() {
        disarm("Vise le code puis appuie sur Scanner.");
        scanner.pause();
        super.onPause();
    }
}
