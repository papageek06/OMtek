package fr.omtek.mobile;

import android.content.ContentValues;
import android.content.Context;
import android.database.Cursor;
import android.database.sqlite.SQLiteDatabase;
import android.database.sqlite.SQLiteOpenHelper;

import java.util.ArrayList;
import java.util.List;
import java.util.UUID;

final class PrototypeStore extends SQLiteOpenHelper {
    record Job(String id, String title, String note, boolean closed) {}
    record Part(String code, String label, int balance) {}
    record Movement(String code, int delta, int balance) {}

    PrototypeStore(Context context) {
        super(context, "prototype.db", null, 1);
    }

    @Override public void onCreate(SQLiteDatabase db) {
        db.execSQL("CREATE TABLE job (id TEXT PRIMARY KEY, title TEXT NOT NULL, note TEXT NOT NULL, closed INTEGER NOT NULL DEFAULT 0)");
        db.execSQL("CREATE TABLE part (code TEXT PRIMARY KEY, label TEXT NOT NULL, balance INTEGER NOT NULL)");
        db.execSQL("CREATE TABLE movement (id TEXT PRIMARY KEY, job_id TEXT REFERENCES job(id), code TEXT NOT NULL REFERENCES part(code), delta INTEGER NOT NULL, balance INTEGER NOT NULL)");
        db.execSQL("INSERT INTO part VALUES ('D0BM-2216', 'Pièce Ricoh', 1), ('D0E34022', 'Pièce Ricoh', 1), ('842564', 'Toner cyan Ricoh', 1), ('66S0Z00', 'Unité d’imagerie Lexmark', 1)");
    }

    @Override public void onConfigure(SQLiteDatabase db) {
        db.setForeignKeyConstraintsEnabled(true);
    }

    @Override public void onUpgrade(SQLiteDatabase db, int oldVersion, int newVersion) {
        throw new IllegalStateException("Migration SQLite manquante");
    }

    String create(String title, String note) {
        String id = UUID.randomUUID().toString();
        ContentValues job = new ContentValues();
        job.put("id", id);
        job.put("title", title);
        job.put("note", note);
        getWritableDatabase().insertOrThrow("job", null, job);
        return id;
    }

    List<Job> jobs() {
        List<Job> jobs = new ArrayList<>();
        try (Cursor rows = getReadableDatabase().rawQuery(
                "SELECT id, title, note, closed FROM job ORDER BY rowid DESC", null)) {
            while (rows.moveToNext()) {
                jobs.add(new Job(rows.getString(0), rows.getString(1), rows.getString(2), rows.getInt(3) != 0));
            }
        }
        return jobs;
    }

    List<Part> parts() {
        List<Part> parts = new ArrayList<>();
        try (Cursor rows = getReadableDatabase().rawQuery(
                "SELECT code, label, balance FROM part ORDER BY label, code", null)) {
            while (rows.moveToNext()) {
                parts.add(new Part(rows.getString(0), rows.getString(1), rows.getInt(2)));
            }
        }
        return parts;
    }

    List<Movement> history(String jobId) {
        List<Movement> movements = new ArrayList<>();
        String filter = jobId == null ? "" : " WHERE job_id = ?";
        String[] args = jobId == null ? null : new String[]{jobId};
        try (Cursor rows = getReadableDatabase().rawQuery(
                "SELECT code, delta, balance FROM movement" + filter + " ORDER BY rowid DESC", args)) {
            while (rows.moveToNext()) {
                movements.add(new Movement(rows.getString(0), rows.getInt(1), rows.getInt(2)));
            }
        }
        return movements;
    }

    void closeJob(String jobId) {
        getWritableDatabase().execSQL("UPDATE job SET closed = 1 WHERE id = ?", new Object[]{jobId});
    }

    void move(String jobId, Part part, int delta) {
        SQLiteDatabase db = getWritableDatabase();
        db.beginTransaction();
        try {
            int balance;
            try (Cursor rows = db.rawQuery("SELECT balance FROM part WHERE code = ?", new String[]{part.code()})) {
                if (!rows.moveToFirst()) {
                    throw new IllegalStateException("Article inconnu");
                }
                balance = Math.addExact(rows.getInt(0), delta);
            }

            db.execSQL("UPDATE part SET balance = ? WHERE code = ?", new Object[]{balance, part.code()});
            ContentValues move = new ContentValues();
            move.put("id", UUID.randomUUID().toString());
            move.put("job_id", jobId);
            move.put("code", part.code());
            move.put("delta", delta);
            move.put("balance", balance);
            db.insertOrThrow("movement", null, move);
            db.setTransactionSuccessful();
        } finally {
            db.endTransaction();
        }
    }
}
