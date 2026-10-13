<?php
/**
 * Dropdown lists people can add to (see services/OptionLists.php).
 *   GET    /options          every list, for the screens (?usage=1 adds how many records use each option, for administrators)
 *   PUT    /options/{id}     administrator: correct the spelling of an option someone added
 *   DELETE /options/{id}     administrator: remove an option someone added, when no record uses it
 * Options are added by saving a record with "Other" and a typed name, never on their own, so a list only holds
 * names that were actually used. Built-in options cannot be renamed or removed.
 */
class OptionsController extends BaseController {

    public function index(): void {
        $user = Middleware::authorize('dropdown_options', 'list');
        $lists = OptionLists::all($this->db);
        if (!empty($_GET['usage']) && RBAC::allows($user['role'], 'option_lists', 'view')) {
            foreach ($lists as $key => &$l) foreach ($l['options'] as &$o) $o['used'] = OptionLists::usage($this->db, $key, $o['value']);
            unset($l, $o);
        }
        $this->sendSuccess($lists);
    }

    public function update(int $id): void {
        $user = Middleware::authorize('option_lists', 'update');
        $row = $this->custom($id);
        $body = $this->getJsonBody();
        $label = OptionLists::tidy((string)($body['label'] ?? ''));
        if (mb_strlen(OptionLists::key($label)) < 2) $this->sendError('VALIDATION_ERROR', 'Type the new name (at least 2 letters).', 400);
        $same = OptionLists::find($this->db, $row['list_key'], $label);
        if ($same && $same['id'] !== (int)$row['id']) {
            $this->sendError('DUPLICATE', "\"{$same['label']}\" is already on this list.", 409);
        }
        // Only the label changes: records keep the stored value, so nothing that uses the option has to be rewritten
        $this->db->prepare('UPDATE dropdown_options SET label = ? WHERE id = ?')->execute([$label, $id]);
        Middleware::logAudit($user['id'], 'OPTION_RENAME', $id, "Renamed \"{$row['label']}\" to \"{$label}\" (" . $row['list_key'] . ')');
        $this->sendSuccess(['id' => $id, 'value' => $row['value'], 'label' => $label]);
    }

    public function delete(int $id): void {
        $user = Middleware::authorize('option_lists', 'delete');
        $row = $this->custom($id);
        $used = OptionLists::usage($this->db, $row['list_key'], $row['value']);
        if ($used > 0) {
            $this->sendError('IN_USE', "\"{$row['label']}\" is used by {$used} record" . ($used === 1 ? '' : 's') . ' and cannot be removed. Rename it instead.', 409);
        }
        $this->db->prepare('DELETE FROM dropdown_options WHERE id = ?')->execute([$id]);
        Middleware::logAudit($user['id'], 'OPTION_DELETE', $id, "Removed \"{$row['label']}\" (" . $row['list_key'] . ')');
        $this->sendSuccess(['message' => 'Removed.']);
    }

    /** An option that people added (built-in ones stay as they are). */
    private function custom(int $id): array {
        $stmt = $this->db->prepare('SELECT * FROM dropdown_options WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row || !OptionLists::exists($row['list_key'])) $this->sendError('NOT_FOUND', 'That option was not found.', 404);
        if ((int)$row['is_builtin'] === 1) $this->sendError('BUILT_IN', 'Built-in options cannot be changed.', 409);
        return $row;
    }
}
