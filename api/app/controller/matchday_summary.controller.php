<?php

/**
 * Spieltags-Zusammenfassung (siehe MatchdaySummaryTrait) und das Glücksrad darin (MatchdayWheelTrait):
 *   GET   /matchday_summary            — noch nicht gesehene Zusammenfassungen der letzten Tage (Auth)
 *   GET   /matchday_summary/:id        — eine eigene Zusammenfassung, zum Wieder-Öffnen aus der Benachrichtigung (Auth)
 *   GET   /matchday_summary/preview    — Vorschau für einen Manager und Spieltag, schreibt nichts (Admin)
 *   GET   /matchday_summary/wheel      — ?matchday_id: ist das Glücksrad für den Spieltag in dieser Liga an? (Admin)
 *   PATCH /matchday_summary/wheel      — {matchday_id, enabled} Glücksrad an/aus (Admin)
 *   PATCH /matchday_summary/seen       — eigene Zusammenfassungen als gesehen markieren (Auth)
 *   POST  /matchday_summary/:id/wheel  — am Glücksrad der eigenen Zusammenfassung drehen (Auth)
 */
class MatchdaySummaryController extends _BaseController
{
    public static array $methodRoles = ['GET' => 'manager', 'POST' => 'manager', 'PATCH' => 'manager', 'DELETE' => 'manager'];

    protected function get(): mixed
    {
        $managerId = $GLOBALS['auth_manager_id'];
        if ($this->id === null) {
            return $this->db->getPendingMatchdaySummaries($managerId);
        }
        if ($this->sub !== null) return $this->methodNotAllowed();

        if ($this->id === 'preview') {
            if (!$this->isAdmin()) return $this->forbidden();
            $previewManagerId = $this->params['manager_id'] ?? null;
            $matchdayId       = $this->params['matchday_id'] ?? null;
            if (!is_string($previewManagerId) || !is_string($matchdayId) || $previewManagerId === '' || $matchdayId === '') {
                http_response_code(400);
                return ['status' => false, 'message' => 'manager_id und matchday_id erforderlich'];
            }
            $summary = $this->db->previewMatchdaySummary($previewManagerId, $matchdayId);
            if ($summary === null) {
                http_response_code(404);
                return ['status' => false, 'message' => 'Für diesen Manager gibt es an diesem Spieltag nichts zu zeigen'];
            }
            return $summary;
        }

        if ($this->id === 'wheel') {
            if (!$this->isAdmin()) return $this->forbidden();
            $matchdayId = $this->params['matchday_id'] ?? null;
            if (!is_string($matchdayId) || $matchdayId === '') {
                http_response_code(400);
                return ['status' => false, 'message' => 'matchday_id erforderlich'];
            }
            return $this->db->getMatchdayWheelSetting($matchdayId);
        }

        $summary = $this->db->getMatchdaySummary($this->id, $managerId);
        if ($summary === null) {
            http_response_code(404);
            return ['status' => false, 'message' => 'Zusammenfassung nicht gefunden'];
        }
        return $summary;
    }

    protected function patch(): mixed
    {
        if ($this->sub !== null) return $this->methodNotAllowed();

        if ($this->id === 'wheel') {
            if (!$this->isAdmin()) return $this->forbidden();
            $body = $this->body();
            $matchdayId = $body['matchday_id'] ?? null;
            $enabled    = $body['enabled'] ?? null;
            if (!is_string($matchdayId) || $matchdayId === '' || !is_bool($enabled)) {
                http_response_code(400);
                return ['status' => false, 'message' => 'matchday_id und enabled erforderlich'];
            }
            return $this->result($this->db->setMatchdayWheel($matchdayId, $enabled, $GLOBALS['auth_manager_id']));
        }

        if ($this->id !== 'seen') return $this->methodNotAllowed();
        $ids = $this->body()['ids'] ?? null;
        if (!is_array($ids)) {
            http_response_code(400);
            return ['status' => false, 'message' => 'ids erforderlich'];
        }
        return ['status' => true, 'updated' => $this->db->markMatchdaySummariesSeen($GLOBALS['auth_manager_id'], $ids)];
    }

    protected function post(): mixed
    {
        if ($this->id === null || $this->sub !== 'wheel') return $this->methodNotAllowed();
        return $this->result($this->db->spinMatchdayWheel($this->id, $GLOBALS['auth_manager_id']));
    }

    protected function delete(): mixed { return $this->methodNotAllowed(); }

    private function forbidden(): array
    {
        http_response_code(403);
        return ['status' => false, 'message' => 'Keine Berechtigung'];
    }

    /** Ergebnis aus der DB-Schicht: ['error' => HTTP-Code, 'message'] oder die Daten */
    private function result(array $result): array
    {
        if (isset($result['error'])) {
            http_response_code($result['error']);
            return ['status' => false, 'message' => $result['message']];
        }
        return ['status' => true] + $result;
    }
}
