import { h, empty } from 'ui';

export async function render(root, params, ctx) {
    ctx.setTitle('Administration', '#/');

    const can = p => ctx.user.permissions.includes(p);

    const sections = [
        { href: '#/admin/utilisateurs', label: 'Utilisateurs', help: 'Comptes, niveaux hiérarchiques, rôles, services', perm: 'users.manage' },
        { href: '#/admin/horaires', label: 'Horaires de travail', help: 'Jours travaillés, heures et pauses', perm: 'schedules.manage' },
        { href: '#/admin/absences', label: 'Congés et absences', help: 'Les demandeurs des tâches concernées sont prévenus', perm: 'schedules.manage' },
        { href: '#/admin/feries', label: 'Jours fériés', help: 'Fixes chaque année ou ponctuels', perm: 'holidays.manage' },
        { href: '#/admin/categories', label: 'Catégories de tâches', help: 'Terrain, administratif, rendez-vous…', perm: 'settings.manage' },
        { href: '#/admin/modeles', label: 'Modèles de rapport', help: 'Plan, sections et consignes des rapports', perm: 'settings.manage' },
        { href: '#/admin/parametres', label: 'Paramètres', help: 'Rappels, planning, sécurité, voix, rapports', perm: 'settings.manage' },
        { href: '#/admin/journal', label: 'Journal d\'audit', help: 'Qui a fait quoi, et quand', perm: 'audit.view' },
    ].filter(s => can(s.perm));

    root.replaceChildren(...(sections.length
        ? sections.map(s => h('a', { class: 'card', href: s.href }, h('strong', {}, s.label), h('div', { class: 'muted small' }, s.help)))
        : [empty('Aucune section d\'administration disponible pour votre compte.')]));

    return null;
}