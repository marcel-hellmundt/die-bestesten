<?php

/**
 * Wrapped — persönlicher Jahresrückblick (siehe WrappedTrait):
 *   GET    /wrapped/status  — Zeitfenster, Banner gesehen?, Daten vorhanden? (Auth)
 *   GET    /wrapped         — das eigene Wrapped, nur im Zeitfenster; Admin jederzeit, ?manager_id = Vorschau (Auth)
 *   PATCH  /wrapped/banner  — Banner gesehen (angesehen oder übersprungen) (Auth)
 *   PATCH  /wrapped/viewed  — Wrapped einmal angesehen (Auth)
 *   DELETE /wrapped/banner  — eigene Banner-Markierung zurücksetzen (Admin, UI-Test)
 */
class WrappedController extends _BaseController
{
    public static array $methodRoles = ['GET' => 'manager', 'POST' => 'manager', 'PATCH' => 'manager', 'DELETE' => 'admin'];

    protected function get(): mixed
    {
        $managerId = $GLOBALS['auth_manager_id'];
        if ($this->id === 'status' && $this->sub === null) {
            return $this->db->getWrappedStatus($managerId);
        }
        if ($this->id !== null) return $this->methodNotAllowed();

        $window = $this->db->wrappedWindow();
        if (!$window['available'] && !$this->isAdmin()) {
            http_response_code(403);
            return ['status' => false, 'available' => false, 'message' => 'Das Wrapped gibt es nur in der Weihnachtszeit'];
        }

        $previewId = $this->params['manager_id'] ?? null;
        if ($previewId !== null && $previewId !== '') {
            if (!$this->isAdmin()) {
                http_response_code(403);
                return ['status' => false, 'message' => 'Keine Berechtigung'];
            }
            $managerId = (string) $previewId;
        }

        $wrapped = $this->db->getWrapped($managerId);
        if ($wrapped === null) {
            http_response_code(404);
            return ['status' => false, 'message' => 'Für dieses Jahr gibt es in dieser Liga nichts zusammenzufassen'];
        }
        return $wrapped;
    }

    protected function patch(): mixed
    {
        if ($this->sub !== null) return $this->methodNotAllowed();
        $managerId = $GLOBALS['auth_manager_id'];
        return match ($this->id) {
            'banner' => ['status' => true, 'stored' => $this->db->markWrappedBanner($managerId)],
            'viewed' => ['status' => true, 'stored' => $this->db->markWrappedViewed($managerId)],
            default  => $this->methodNotAllowed(),
        };
    }

    protected function delete(): mixed
    {
        if ($this->id !== 'banner' || $this->sub !== null) return $this->methodNotAllowed();
        return ['status' => true, 'stored' => $this->db->resetWrappedBanner($GLOBALS['auth_manager_id'])];
    }

    protected function post(): mixed { return $this->methodNotAllowed(); }
}
