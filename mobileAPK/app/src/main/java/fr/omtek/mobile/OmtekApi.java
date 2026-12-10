package fr.omtek.mobile;

import org.json.JSONArray;
import org.json.JSONObject;
import org.json.JSONTokener;

import java.io.ByteArrayOutputStream;
import java.io.IOException;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;

final class OmtekApi {
    private final String baseUrl;

    OmtekApi(int port) {
        baseUrl = "http://127.0.0.1:" + port + "/api";
    }

    Session login(String email, String password) throws Exception {
        JSONObject body = new JSONObject().put("email", email).put("password", password);
        JSONObject result = (JSONObject) request("POST", "/auth/login", body, null);
        return new Session(this, result.getString("token"), result.getJSONObject("user"));
    }

    record Session(OmtekApi api, String token, JSONObject user) {
        JSONArray list(String path) throws Exception {
            return (JSONArray) api.request("GET", path, null, token);
        }

        JSONObject detail(String path) throws Exception {
            return (JSONObject) api.request("GET", path, null, token);
        }

        JSONObject createIntervention(long siteId, String title, String note, String key) throws Exception {
            JSONObject body = new JSONObject().put("siteId", siteId)
                    .put("type", "DEPANNAGE").put("statut", "A_FAIRE")
                    .put("title", title).put("notesTech", note);
            return (JSONObject) api.request("POST", "/interventions", body, token, key);
        }

        JSONArray matchLabel(JSONArray candidates) throws Exception {
            JSONObject body = new JSONObject().put("candidates", candidates);
            return (JSONArray) api.request("POST", "/pieces/label-matches", body, token);
        }

        JSONObject createPiece(String reference, String alias, String label, String category) throws Exception {
            JSONObject body = new JSONObject().put("reference", reference).put("refBis", alias)
                    .put("libelle", label).put("categorie", category);
            return (JSONObject) api.request("POST", "/pieces", body, token);
        }

        JSONObject moveGeneralStock(long pieceId, int delta, String key) throws Exception {
            JSONObject body = new JSONObject().put("pieceId", pieceId).put("quantityDelta", delta);
            return (JSONObject) api.request("POST", "/stocks/general/movements", body, token, key);
        }

        void logout() throws Exception {
            api.request("POST", "/auth/logout", null, token);
        }
    }

    private Object request(String method, String path, JSONObject body, String token) throws Exception {
        return request(method, path, body, token, null);
    }

    private Object request(String method, String path, JSONObject body, String token, String key) throws Exception {
        HttpURLConnection connection = (HttpURLConnection) new URL(baseUrl + path).openConnection();
        try {
            connection.setInstanceFollowRedirects(false);
            connection.setConnectTimeout(5000);
            connection.setReadTimeout(10000);
            connection.setRequestMethod(method);
            connection.setRequestProperty("Accept", "application/json");
            if (token != null) {
                connection.setRequestProperty("Authorization", "Bearer " + token);
            }
            if (key != null) {
                connection.setRequestProperty("Idempotency-Key", key);
            }
            if (body != null) {
                byte[] data = body.toString().getBytes(StandardCharsets.UTF_8);
                connection.setRequestProperty("Content-Type", "application/json");
                connection.setDoOutput(true);
                connection.setFixedLengthStreamingMode(data.length);
                try (var output = connection.getOutputStream()) {
                    output.write(data);
                }
            }

            int status = connection.getResponseCode();
            if (status < 200 || status >= 300) {
                throw new HttpError(status);
            }
            try (var input = connection.getInputStream()) {
                var bytes = new ByteArrayOutputStream();
                byte[] buffer = new byte[4096];
                for (int count; (count = input.read(buffer)) != -1;) {
                    bytes.write(buffer, 0, count);
                }
                return new JSONTokener(new String(bytes.toByteArray(), StandardCharsets.UTF_8)).nextValue();
            }
        } finally {
            connection.disconnect();
        }
    }

    static final class HttpError extends IOException {
        final int status;

        HttpError(int status) {
            this.status = status;
        }
    }
}
