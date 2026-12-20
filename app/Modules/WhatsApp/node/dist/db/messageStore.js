/**
 * Journal des messages envoyés - table wa_message_log.
 *
 * Une ligne par message (texte ET fichier) : un nouvel essai transmis par
 * Laravel (logId) met à jour la ligne du message au lieu d'en créer une
 * autre, et un message déjà parti n'est jamais renvoyé. Laravel
 * LIT cette même table directement (même base de données) pour les onglets
 * admin "Messages envoyés" / "Messages échoués" / "Statistiques" (avec
 * ventilation par module), et pilote le retry en rappelant
 * POST /send-message ou /send-file via WhatsAppBridgeClient (le Node n'a
 * donc pas besoin de fonctions de lecture ici).
 */
import { pool } from './connection.js';
export async function createMessageLog(input) {
    const [result] = await pool.query(`INSERT INTO wa_message_log
            (recipient, message, context, module, file_name, media_type, file_disk, file_path,
             status, attempts, queued_at, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'sending', 1, NOW(), NOW(), NOW())`, [
        input.recipient,
        input.message,
        input.context ?? null,
        input.module ?? null,
        input.fileName ?? null,
        input.mediaType ?? 'text',
        input.fileDisk ?? null,
        input.filePath ?? null,
    ]);
    return result.insertId;
}
export async function markMessageSent(id) {
    await pool.query(`UPDATE wa_message_log SET status = 'sent', sent_at = NOW(), updated_at = NOW() WHERE id = ?`, [id]);
}
export async function markMessageFailed(id, error) {
    await pool.query(`UPDATE wa_message_log SET status = 'failed', last_error = ?, updated_at = NOW() WHERE id = ?`, [error.substring(0, 2000), id]);
}
/**
 * Ligne du journal pour une tentative : celle du message si Laravel la
 * transmet (nouvel essai du même message), sinon une nouvelle.
 * alreadySent : le message est déjà parti, il ne doit pas être renvoyé.
 */
export async function openMessageLog(logId, input) {
    if (logId) {
        const [rows] = await pool.query('SELECT status FROM wa_message_log WHERE id = ? AND recipient = ? LIMIT 1', [logId, input.recipient]);
        if (rows.length > 0) {
            if (rows[0].status === 'sent')
                return { logId, alreadySent: true };
            await pool.query(`UPDATE wa_message_log
                    SET status = 'sending', attempts = attempts + 1, last_error = NULL, updated_at = NOW()
                  WHERE id = ?`, [logId]);
            return { logId, alreadySent: false };
        }
    }
    return { logId: await createMessageLog(input), alreadySent: false };
}
