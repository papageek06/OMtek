package fr.omtek.mobile;

import org.json.JSONObject;

import java.io.IOException;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;

final class LocalPartsApi {
    private static final String BASE_URL = "http://127.0.0.1:8001/api";

    static JSONObject create(String email, String password, String reference, String label) throws Exception {
        JSONObject credentials = new JSONObject().put("email", email).put("password", password);
        String token = post("/auth/login", credentials, null, 200).getString("token");
        JSONObject piece = new JSONObject().put("reference", reference).put("libelle", label);
        return post("/pieces", piece, token, 201);
    }

    private static JSONObject post(String path, JSONObject body, String token, int expectedStatus) throws Exception {
        HttpURLConnection connection = (HttpURLConnection) new URL(BASE_URL + path).openConnection();
        try {
            connection.setInstanceFollowRedirects(false);
            connection.setConnectTimeout(5000);
            connection.setReadTimeout(10000);
            connection.setRequestMethod("POST");
            connection.setRequestProperty("Content-Type", "application/json");
            connection.setRequestProperty("Accept", "application/json");
            if (token != null) {
                connection.setRequestProperty("Authorization", "Bearer " + token);
            }
            byte[] data = body.toString().getBytes(StandardCharsets.UTF_8);
            connection.setDoOutput(true);
            connection.setFixedLengthStreamingMode(data.length);
            try (var output = connection.getOutputStream()) {
                output.write(data);
            }
            int status = connection.getResponseCode();
            if (status != expectedStatus) {
                throw new ApiException(status);
            }
            try (var input = connection.getInputStream()) {
                var bytes = new java.io.ByteArrayOutputStream();
                byte[] buffer = new byte[4096];
                for (int count; (count = input.read(buffer)) != -1;) {
                    bytes.write(buffer, 0, count);
                }
                return new JSONObject(new String(bytes.toByteArray(), StandardCharsets.UTF_8));
            }
        } finally {
            connection.disconnect();
        }
    }

    static final class ApiException extends IOException {
        final int status;

        ApiException(int status) {
            this.status = status;
        }
    }
}
