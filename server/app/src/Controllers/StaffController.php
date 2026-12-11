<?php
declare(strict_types=1);
namespace LTI\Controllers;
use LTI\{Auth, Audit, Db, Http, HttpError};
final class StaffController {
    public static function list(): array {
        Auth::require('staff.view');
        return ['items' => array_map(function ($r) { return ['id' => (int)$r['id'], 'email' => $r['email'], 'fullName' => $r['full_name'], 'role' => $r['role'], 'roleName' => $r['role_name'], 'isActive' => (bool)$r['is_active'], 'avatarUrl' => DocumentController::avatarUrl((int)$r['id']), 'phone' => $r['phone'], 'lastLoginAt' => $r['last_login_at']]; },
            Db::all('SELECT u.id,u.email,u.full_name,u.phone,u.is_active,u.last_login_at,r.code role,r.name role_name FROM users u JOIN roles r ON r.id=u.role_id ORDER BY u.full_name'))];
    }
    /** Add a staff member. The account starts without a usable password; the response carries a one-time 60-minute link for them to set one.
     *  Only an owner may create owners or administrators; client (traveler) accounts are not created here. */
    public static function create(): array {
        $admin = Auth::require('staff.manage'); $d = Http::body();
        $name = trim((string)($d['fullName'] ?? '')); $email = mb_strtolower(trim((string)($d['email'] ?? ''))); $role = (string)($d['role'] ?? '');
        $err = [];
        if ($name === '' || mb_strlen($name) > 120) $err['fullName'] = 'Enter the person’s full name';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) $err['email'] = 'Enter a valid email address';
        $r = Db::one('SELECT id, code, is_staff FROM roles WHERE code=?', [$role]);
        if (!$r || !(int)$r['is_staff']) $err['role'] = 'Choose a staff role';
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        if (in_array($role, ['owner', 'admin'], true) && $admin['role'] !== 'owner') throw new HttpError(403, 'Only the owner can add owners or administrators');
        if (Db::one('SELECT id FROM users WHERE email=?', [$email])) throw new HttpError(409, 'An account with this email already exists', ['email' => 'Already in use']);
        // The owner (or an administrator) may set the first password directly; otherwise the person gets a one-time link.
        $pw = isset($d['password']) ? (string)$d['password'] : ''; if ($pw !== '') Auth::validatePassword($pw);
        $id = Db::insert("INSERT INTO users (email, full_name, password_hash, role_id, is_active, created_at, updated_at) VALUES (?,?,?,?,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())", [$email, $name, $pw !== '' ? password_hash($pw, PASSWORD_DEFAULT) : '!', (int)$r['id']]);
        Audit::log((int)$admin['id'], 'staff.created', 'user', $id, ['role' => $role, 'passwordSetByAdmin' => $pw !== '']);
        $out = ['staff' => ['id' => $id, 'email' => $email, 'fullName' => $name, 'role' => $role]];
        return $pw !== '' ? $out + ['passwordSet' => true] : $out + AuthController::issueResetLink((int)$admin['id'], $id);
    }
    public static function setActive(array $p): array {
        $admin = Auth::require('staff.manage'); $d = Http::body(); $id = (int)$p['id']; $active = !empty($d['isActive']);
        if ($id === (int)$admin['id'] && !$active) throw new HttpError(422, 'You cannot deactivate your own account');
        $t = Db::one('SELECT u.id, r.code role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]);
        if (!$t) throw new HttpError(404, 'Staff member not found');
        if ($t['role'] === 'owner' && $admin['role'] !== 'owner') throw new HttpError(403, 'Only the owner can change the owner account');
        Db::exec('UPDATE users SET is_active=? WHERE id=?', [$active ? 1 : 0, $id]);
        Audit::log((int)$admin['id'], $active ? 'staff.reactivated' : 'staff.deactivated', 'user', $id);
        return ['ok' => true];
    }

    /** Owner/admin edits a staff account: name, email (must stay unique), phone and role. Only the owner may touch the owner or grant owner/admin. */
    public static function update(array $p): array {
        $admin = Auth::require('staff.manage'); $d = Http::body(); $id = (int)$p['id'];
        $t = Db::one('SELECT u.*, r.code role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]);
        if (!$t) throw new HttpError(404, 'Staff member not found');
        if ($t['role'] === 'owner' && $admin['role'] !== 'owner') throw new HttpError(403, 'Only the owner can change the owner account');
        $set = []; $args = []; $err = [];
        if (array_key_exists('fullName', $d)) { $n = trim((string)$d['fullName']); if ($n === '' || mb_strlen($n) > 120) $err['fullName'] = 'Enter the person’s full name'; else { $set[] = 'full_name=?'; $args[] = $n; } }
        if (array_key_exists('email', $d)) { $e = mb_strtolower(trim((string)$d['email']));
            if (!filter_var($e, FILTER_VALIDATE_EMAIL) || mb_strlen($e) > 190) $err['email'] = 'Enter a valid email address';
            elseif (Db::one('SELECT id FROM users WHERE email=? AND id<>?', [$e, $id])) $err['email'] = 'Another account already uses this email. Each account needs its own email.';
            else { $set[] = 'email=?'; $args[] = $e; } }
        if (array_key_exists('phone', $d)) { $ph = trim((string)$d['phone']); if (mb_strlen($ph) > 40) $err['phone'] = 'Too long'; else { $set[] = 'phone=?'; $args[] = $ph === '' ? null : $ph; } }
        if (array_key_exists('role', $d) && (string)$d['role'] !== $t['role']) { $role = (string)$d['role']; $r = Db::one('SELECT id, is_staff FROM roles WHERE code=?', [$role]);
            if (!$r || !(int)$r['is_staff']) $err['role'] = 'Choose a staff role';
            elseif ((in_array($role, ['owner', 'admin'], true) || $t['role'] === 'owner') && $admin['role'] !== 'owner') throw new HttpError(403, 'Only the owner can grant or remove owner and administrator roles');
            elseif ($id === (int)$admin['id'] && $t['role'] === 'owner') $err['role'] = 'You cannot remove your own owner role';
            else { $set[] = 'role_id=?'; $args[] = (int)$r['id']; } }
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        if ($set) { $args[] = $id; Db::exec('UPDATE users SET ' . implode(',', $set) . ', updated_at=UTC_TIMESTAMP() WHERE id=?', $args); Audit::log((int)$admin['id'], 'staff.updated', 'user', $id, ['fields' => array_keys(array_intersect_key($d, ['fullName' => 1, 'email' => 1, 'phone' => 1, 'role' => 1]))]); }
        return ['ok' => true];
    }
    /** Owner/admin sets a new password for a staff member directly (no link needed). The owner's password can only be set by the owner. */
    public static function setPassword(array $p): array {
        $admin = Auth::require('staff.manage'); $d = Http::body(); $id = (int)$p['id']; $pw = (string)($d['password'] ?? '');
        $t = Db::one('SELECT u.id, r.code role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [$id]);
        if (!$t) throw new HttpError(404, 'Staff member not found');
        if ($t['role'] === 'owner' && $admin['role'] !== 'owner') throw new HttpError(403, 'Only the owner can change the owner’s password');
        Auth::validatePassword($pw);
        Db::exec('UPDATE users SET password_hash=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
        Db::exec('UPDATE password_resets SET used_at=UTC_TIMESTAMP() WHERE user_id=? AND used_at IS NULL', [$id]);
        Audit::log((int)$admin['id'], 'staff.password_set', 'user', $id);
        return ['ok' => true];
    }
    /** The signed-in person's own profile. */
    public static function profile(): array { $u = Auth::require(); $r = Db::one('SELECT u.id, u.email, u.full_name, u.phone, r.name role_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=?', [(int)$u['id']]);
        return ['profile' => ['id' => (int)$r['id'], 'email' => $r['email'], 'fullName' => $r['full_name'], 'phone' => $r['phone'], 'roleName' => $r['role_name'], 'avatarUrl' => DocumentController::avatarUrl((int)$r['id'])]]; }
    /** Change own name/phone; changing own email needs the current password. */
    public static function updateProfile(): array { $u = Auth::require(); $d = Http::body(); $id = (int)$u['id']; $set = []; $args = []; $err = [];
        $cur = Db::one('SELECT password_hash, email FROM users WHERE id=?', [$id]);
        if (array_key_exists('fullName', $d)) { $n = trim((string)$d['fullName']); if ($n === '' || mb_strlen($n) > 120) $err['fullName'] = 'Enter your full name'; else { $set[] = 'full_name=?'; $args[] = $n; } }
        if (array_key_exists('phone', $d)) { $ph = trim((string)$d['phone']); if (mb_strlen($ph) > 40) $err['phone'] = 'Too long'; else { $set[] = 'phone=?'; $args[] = $ph === '' ? null : $ph; } }
        if (array_key_exists('email', $d) && mb_strtolower(trim((string)$d['email'])) !== $cur['email']) { $e = mb_strtolower(trim((string)$d['email']));
            if (!password_verify((string)($d['currentPassword'] ?? ''), (string)$cur['password_hash'])) $err['currentPassword'] = 'Enter your current password to change your email';
            elseif (!filter_var($e, FILTER_VALIDATE_EMAIL) || mb_strlen($e) > 190) $err['email'] = 'Enter a valid email address';
            elseif (Db::one('SELECT id FROM users WHERE email=? AND id<>?', [$e, $id])) $err['email'] = 'Another account already uses this email';
            else { $set[] = 'email=?'; $args[] = $e; } }
        if ($err) throw new HttpError(422, 'Please check the highlighted fields', $err);
        if ($set) { $args[] = $id; Db::exec('UPDATE users SET ' . implode(',', $set) . ', updated_at=UTC_TIMESTAMP() WHERE id=?', $args); Audit::log($id, 'profile.updated', 'user', $id); }
        return self::profile(); }
    public static function changeOwnPassword(): array { $u = Auth::require(); $d = Http::body(); $id = (int)$u['id'];
        $cur = Db::one('SELECT password_hash FROM users WHERE id=?', [$id]);
        if (!password_verify((string)($d['currentPassword'] ?? ''), (string)$cur['password_hash'])) throw new HttpError(422, 'Please check the highlighted fields', ['currentPassword' => 'Your current password is not correct']);
        Auth::validatePassword((string)($d['password'] ?? ''));
        Db::exec('UPDATE users SET password_hash=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [password_hash((string)$d['password'], PASSWORD_DEFAULT), $id]);
        Audit::log($id, 'profile.password_changed', 'user', $id); return ['ok' => true]; }
}
