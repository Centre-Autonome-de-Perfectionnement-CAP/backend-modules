<?php

namespace App\Modules\Devoirs\Services;

use App\Modules\Devoirs\Models\AuditLog;
use App\Modules\Devoirs\Models\Devoir;
use Carbon\Carbon;

/**
 * Exports : ICS (DOC-02), PDF convocations/planning (DOC-01, DOC-04),
 * liaison CAP Notes (§2.2, §15.1).
 */
class ExportService
{
    // ── ICS (DOC-02) ──────────────────────────────────────────────────────

    /**
     * Calendrier ICS signé pour un utilisateur (abonnement URL ou téléchargement).
     */
    public function ics(array $evenements, string $calNom = 'CAP Devoirs'): string
    {
        $lignes = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//CAP-EPAC//CAP Devoirs//FR',
            'CALSCALE:GREGORIAN',
            'X-WR-CALNAME:' . $calNom,
            'X-WR-TIMEZONE:Africa/Porto-Novo',
        ];

        foreach ($evenements as $ev) {
            $start = str_replace(['-', 'T', ':'], '', $ev['start']);   // 20261212T080000
            $end   = str_replace(['-', 'T', ':'], '', $ev['end']);
            $uid   = 'devoir-' . $ev['id'] . '@cap-epac.online';

            $lignes[] = 'BEGIN:VEVENT';
            $lignes[] = 'UID:' . $uid;
            $lignes[] = 'DTSTART;TZID=Africa/Porto-Novo:' . $start;
            $lignes[] = 'DTEND;TZID=Africa/Porto-Novo:' . $end;
            $lignes[] = 'SUMMARY:' . $this->icsEscape($ev['title']);
            $lignes[] = 'LOCATION:' . $this->icsEscape($ev['salle'] ?? '');
            $lignes[] = 'STATUS:' . ($ev['statut'] === 'annule' ? 'CANCELLED' : 'CONFIRMED');
            $lignes[] = 'DTSTAMP:' . now()->format('Ymd\THis\Z');
            $lignes[] = 'END:VEVENT';
        }

        $lignes[] = 'END:VCALENDAR';

        return implode("\r\n", $lignes) . "\r\n";
    }

    // ── PDF convocation surveillant (DOC-01, DOC-04) ──────────────────────

    public function convocationPdf(int $surveillanceId): string
    {
        $surv = \App\Modules\Devoirs\Models\DevoirSurveillance::with([
            'devoir.classes', 'devoir.salles',
        ])->findOrFail($surveillanceId);

        $devoir = $surv->devoir;
        $html   = view('devoirs.convocation', compact('surv', 'devoir'))->render();

        return \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)
            ->setPaper('a5', 'portrait')
            ->output();
    }

    // ── Liaison CAP Notes (§2.2, §15.1) ──────────────────────────────────

    /**
     * Pré-crée l'évaluation dans CAP Notes à la clôture du devoir.
     * Tolère l'absence du module Notes (INT-04).
     */
    public function preparerNotes(Devoir $devoir, object $auteur, string $role): bool
    {
        try {
            if (!class_exists(\App\Modules\Notes\Services\GradeCalculationService::class)) {
                return false;
            }

            // Chercher s'il existe déjà une évaluation liée
            $existe = \Illuminate\Support\Facades\DB::table('lmd_system_grades')
                ->where('devoir_id', $devoir->id)
                ->exists();

            if ($existe) {
                return true;
            }

            // Pré-créer via la table (écriture directe contrôlée,
            // le module Notes expose cette table partagée — §3)
            \Illuminate\Support\Facades\DB::table('lmd_system_grades')->insert([
                'devoir_id'      => $devoir->id,
                'course_id'      => $devoir->matiere_id,
                'academic_year_id' => $devoir->annee_academique_id,
                'type'           => 'cc',
                'title'          => $devoir->intitule,
                'max_grade'      => 20,
                'coefficient'    => $devoir->ponderation ?? 1,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            AuditLog::ecrire($auteur, $role, 'preparer_notes', 'devoir', $devoir->id);

            return true;
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ExportService: liaison Notes échouée', [
                'devoir_id' => $devoir->id, 'erreur' => $e->getMessage(),
            ]);
            return false;
        }
    }

    // ── Internes ──────────────────────────────────────────────────────────

    private function icsEscape(string $s): string
    {
        return str_replace(["\n", "\r", ',', ';', '\\'], ['\\n', '', '\\,', '\\;', '\\\\'], $s);
    }
}
