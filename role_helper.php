<?php
/**
 * ProjectRBI Role Helper
 * Include after session_start() on every page
 * Provides: $user_role, $is_superadmin, $is_chairperson, $is_secretary, $is_kagawad, $can_edit, $can_register
 */

if (!isset($_SESSION['admin'])) {
    header("Location: admin.php"); exit();
}

$user_role      = $_SESSION['role'] ?? 'Kagawad';
$user_fullname  = $_SESSION['full_name'] ?? $_SESSION['admin'];
$is_superadmin  = ($user_role === 'Super Admin');
$is_chairperson = ($user_role === 'Chairperson');
$is_secretary   = ($user_role === 'Secretary');
$is_kagawad     = ($user_role === 'Kagawad');

// What each role can do
$can_edit        = $is_superadmin || $is_chairperson || $is_secretary;
$can_register    = $is_superadmin || $is_chairperson || $is_secretary;
$can_manage_docs = $is_superadmin || $is_chairperson || $is_secretary;
$can_approve     = $is_superadmin || $is_chairperson;
$can_manage_accs = $is_superadmin; // Only Super Admin can manage accounts
$view_only       = $is_kagawad;

// Role badge info for UI
$role_badges = [
    'Super Admin' => ['label'=>'Super Admin',      'color'=>'#dc2626', 'bg'=>'rgba(220,38,38,.15)',   'icon'=>'fa-shield-halved'],
    'Chairperson' => ['label'=>'Brgy. Chairperson','color'=>'#f59e0b', 'bg'=>'rgba(245,158,11,.15)',  'icon'=>'fa-star'],
    'Secretary'   => ['label'=>'Secretary',         'color'=>'#3b82f6', 'bg'=>'rgba(59,130,246,.15)',  'icon'=>'fa-user-tie'],
    'Kagawad'     => ['label'=>'Kagawad',            'color'=>'#10b981', 'bg'=>'rgba(16,185,129,.15)',  'icon'=>'fa-shield-alt'],
];
$rbadge = $role_badges[$user_role] ?? $role_badges['Kagawad'];

require_once __DIR__ . '/csrf_helper.php';