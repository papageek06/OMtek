package fr.omtek.mobile;

import android.content.Context;
import android.net.Uri;

import com.google.android.gms.tasks.Tasks;
import com.google.mlkit.vision.barcode.BarcodeScanning;
import com.google.mlkit.vision.barcode.common.Barcode;
import com.google.mlkit.vision.common.InputImage;
import com.google.mlkit.vision.text.TextRecognition;
import com.google.mlkit.vision.text.latin.TextRecognizerOptions;

import org.json.JSONArray;

import java.io.IOException;
import java.util.ArrayList;
import java.util.LinkedHashSet;
import java.util.List;
import java.util.Set;
import java.util.concurrent.TimeUnit;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

final class StockLabelReader {
    private static final Pattern REFERENCE = Pattern.compile("[A-Z0-9]+(?:[ /-][A-Z0-9]+)*",
            Pattern.CASE_INSENSITIVE);
    private static final Pattern TOKEN = Pattern.compile("[A-Z0-9]+(?:[-/][A-Z0-9]+)*",
            Pattern.CASE_INSENSITIVE);

    private static final Pattern PACKAGE_QUANTITY = Pattern.compile(
            "\\b(?:QTY|QUANTITY|QUANTITÉ)\\s*[:=]?\\s*(\\d{1,4})\\b",
            Pattern.CASE_INSENSITIVE | Pattern.UNICODE_CASE);

    record Reading(String text, List<String> codes, JSONArray candidates) {
        String packageQuantity() {
            Matcher match = PACKAGE_QUANTITY.matcher(text);
            if (match.find()) {
                int quantity = Integer.parseInt(match.group(1));
                if (quantity > 0) {
                    return Integer.toString(quantity);
                }
            }
            return "";
        }
    }

    static Reading read(Context context, Uri uri) throws Exception {
        InputImage image = InputImage.fromFilePath(context, uri);
        List<String> codes = new ArrayList<>();
        String text = "";
        boolean textRead = false;
        boolean codesRead = false;
        try (var recognizer = TextRecognition.getClient(TextRecognizerOptions.DEFAULT_OPTIONS);
             var scanner = BarcodeScanning.getClient()) {
            var textTask = recognizer.process(image);
            var codeTask = scanner.process(image);
            try {
                text = Tasks.await(textTask, 12, TimeUnit.SECONDS).getText();
                textRead = true;
            } catch (java.util.concurrent.ExecutionException | java.util.concurrent.TimeoutException ignored) {
                // A failed OCR pass can still yield usable barcodes.
            }
            try {
                for (Barcode barcode : Tasks.await(codeTask, 12, TimeUnit.SECONDS)) {
                    String value = barcode.getRawValue();
                    if (value != null && !value.trim().isEmpty()) {
                        codes.add(value);
                    }
                }
                codesRead = true;
            } catch (java.util.concurrent.ExecutionException | java.util.concurrent.TimeoutException ignored) {
                // OCR can still yield a reference without a decoded barcode.
            }
        }
        if (!textRead && !codesRead) {
            throw new IOException("Impossible de lire la photo de l’étiquette.");
        }
        Set<String> candidates = new LinkedHashSet<>();
        for (String code : codes) {
            addCandidate(candidates, code);
            collect(candidates, code);
        }
        collect(candidates, text);
        return new Reading(text, codes, new JSONArray(candidates));
    }

    static Reading fromCode(String code) {
        String value = code.trim();
        Set<String> candidates = new LinkedHashSet<>();
        if (value.length() <= 60 && REFERENCE.matcher(value).matches()) {
            candidates.add(value);
        }
        collect(candidates, value);
        return new Reading("", java.util.Collections.singletonList(value), new JSONArray(candidates));
    }

    private static void collect(Set<String> candidates, String text) {
        for (String line : text.split("\\R")) {
            String trimmed = line.trim();
            if (REFERENCE.matcher(trimmed).matches()) {
                addCandidate(candidates, trimmed);
            }
            Matcher matcher = TOKEN.matcher(trimmed.replaceAll("\\s*-\\s*", "-"));
            while (matcher.find()) {
                addCandidate(candidates, matcher.group());
            }
        }
    }

    private static void addCandidate(Set<String> candidates, String value) {
        String candidate = value.trim();
        String compact = candidate.replaceAll("[^A-Za-z0-9]", "");
        if (candidates.size() < 60 && (compact.length() >= 5
                || (compact.length() >= 3 && compact.chars().anyMatch(Character::isLetter))) && candidate.length() <= 60
                && compact.chars().anyMatch(Character::isDigit)) {
            candidates.add(candidate);
        }
    }
}
