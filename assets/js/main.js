/**
 * University Management System - Global JavaScript
 * Handles UI interactions, mobile responsiveness, and client-side filtering.
 */

document.addEventListener('DOMContentLoaded', () => {
    // 1. Mobile Sidebar Toggle (Robust Event Delegation)
    document.addEventListener('click', (e) => {
        const toggle = e.target.closest('#menuToggle') || e.target.closest('#sidebarToggle');
        const overlay = e.target.closest('#sidebarOverlay');
        const sidebar = document.querySelector('.sidebar');
        const mainContent = document.querySelector('.main-content');
        const actualOverlay = document.getElementById('sidebarOverlay');

        if (toggle) {
            console.log('Sidebar Toggle Clicked:', toggle.id);
            if (sidebar) sidebar.classList.toggle('active');
            if (mainContent) mainContent.classList.toggle('sidebar-active');
            if (actualOverlay) actualOverlay.classList.toggle('active');
            e.preventDefault();
        } else if (overlay || (window.innerWidth <= 1024 && sidebar && sidebar.classList.contains('active') && !sidebar.contains(e.target))) {
            console.log('Sidebar Close Action (outside click or overlay)');
            if (sidebar) sidebar.classList.remove('active');
            if (mainContent) mainContent.classList.remove('sidebar-active');
            if (actualOverlay) actualOverlay.classList.remove('active');
        }
    });

    console.log('Main.js Sidebar Logic Initialized');

    // 2. Client-side Table Search/Filter
    function performSearch(input) {
        const searchTerm = input.value.toLowerCase().trim();
        let container = input.closest('.dashboard-content') ||
            input.closest('.main-content') ||
            input.closest('section') ||
            input.closest('.content-card') ||
            document.querySelector('.dashboard-content.active');

        if (!container) return;

        let searchTarget = container.querySelector('.data-table, .results-table, .ea-table, table, .cards-grid, .info-cards-grid, .courses-grid');

        if (!searchTarget && (container.classList.contains('cards-grid') || container.querySelector('.info-card') || container.querySelector('.content-card'))) {
            searchTarget = container;
        }

        if (!searchTarget) return;

        const isTable = searchTarget.tagName === 'TABLE' || searchTarget.querySelector('table');
        const targetTable = searchTarget.tagName === 'TABLE' ? searchTarget : searchTarget.querySelector('table');

        let items;
        if (isTable && targetTable) {
            items = targetTable.querySelectorAll('tbody tr:not(.no-results-row)');
        } else {
            items = searchTarget.querySelectorAll('.info-card, .card, .stat-card, .content-card');
        }

        if (!items) return;

        let matchCount = 0;
        items.forEach(item => {
            if (item.classList.contains('details-row')) {
                item.classList.add('hidden');
                return;
            }

            const text = item.textContent.toLowerCase();
            if (searchTerm === '' || text.includes(searchTerm)) {
                item.style.display = '';
                matchCount++;
            } else {
                item.style.display = 'none';
            }
        });

        // Handle "No results" message
        if (isTable && targetTable) {
            let noResultsMsg = targetTable.querySelector('.no-results-row');
            if (matchCount === 0 && searchTerm !== '') {
                if (!noResultsMsg) {
                    const row = document.createElement('tr');
                    row.className = 'no-results-row';
                    const colCount = targetTable.querySelectorAll('thead th, tbody tr td').length || 8;
                    row.innerHTML = `<td colspan="${colCount}" style="text-align: center; padding: 20px; color: #718096;"><i class="fas fa-search"></i> No results found for "${input.value}".</td>`;
                    targetTable.querySelector('tbody').appendChild(row);
                }
            } else if (noResultsMsg) {
                noResultsMsg.remove();
            }
        }
    }

    // Live Search: Trigger filtering as the user types
    document.addEventListener('input', (e) => {
        if (e.target.classList.contains('tab-search')) {
            performSearch(e.target);
        }
    });

    document.addEventListener('keydown', (e) => {
        // Block Enter key from submitting forms when focused on a checkbox or search input
        if (e.key === 'Enter') {
            if (e.target.classList.contains('tab-search')) {
                e.preventDefault();
                performSearch(e.target);
                return false;
            }
            if (e.target.type === 'checkbox') {
                e.preventDefault();
                return false;
            }
        }
    });

    // 3. Modal Handling (Generic)
    const modalTriggers = document.querySelectorAll('[data-modal]');
    const closeBtns = document.querySelectorAll('.close-btn, .btn-close-modal');

    modalTriggers.forEach(trigger => {
        trigger.addEventListener('click', () => {
            const modalId = trigger.getAttribute('data-modal');
            const modal = document.getElementById(modalId);
            if (modal) {
                // Populate Edit Modal if applicable
                if (modalId === 'edit-student-modal') {
                    document.getElementById('edit-user-id').value = trigger.getAttribute('data-id');
                    document.getElementById('edit-first-name').value = trigger.getAttribute('data-firstname');
                    document.getElementById('edit-last-name').value = trigger.getAttribute('data-lastname');
                    document.getElementById('edit-email').value = trigger.getAttribute('data-email');
                    document.getElementById('edit-matricule').value = trigger.getAttribute('data-matricule');

                    const deptId = trigger.getAttribute('data-dept');
                    const programId = trigger.getAttribute('data-program');
                    const level = trigger.getAttribute('data-level');

                    const deptSelect = document.getElementById('edit-dept');
                    const progSelect = document.getElementById('edit-program');
                    const levelSelect = document.getElementById('edit-level');

                    if (deptSelect) deptSelect.value = deptId || '';
                    if (levelSelect) levelSelect.value = level || '1';

                    // Trigger program filtering
                    if (deptSelect) {
                        filterPrograms(deptSelect, progSelect, programId);
                    }
                }

                modal.style.display = 'flex';
                document.body.style.overflow = 'hidden'; // Prevent scroll
            }
        });
    });

    // Helper to filter programs by department
    function filterPrograms(deptSelect, progSelect, selectedProgramId = null) {
        const deptId = deptSelect.value;
        const options = progSelect.querySelectorAll('option');
        let firstVisible = null;

        options.forEach(opt => {
            if (!opt.value) return; // Skip placeholder
            if (opt.getAttribute('data-dept') === deptId) {
                opt.style.display = '';
                if (!firstVisible) firstVisible = opt.value;
            } else {
                opt.style.display = 'none';
            }
        });

        progSelect.value = selectedProgramId || firstVisible || '';
    }

    // Attach listeners to all department selectors
    document.querySelectorAll('.dept-selector').forEach(select => {
        select.addEventListener('change', function () {
            const modal = this.closest('.modal');
            const progSelect = modal.querySelector('.program-selector');
            if (progSelect) {
                filterPrograms(this, progSelect);
            }
        });
    });

    closeBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const modal = btn.closest('.modal');
            if (modal) {
                modal.style.display = 'none';
                document.body.style.overflow = '';
            }
        });
    });

    // Event delegation for View Course buttons
    document.addEventListener('click', function (e) {
        if (e.target.closest('.course-view-btn')) {
            const btn = e.target.closest('.course-view-btn');
            if (typeof viewCourseDetails === 'function') {
                viewCourseDetails({
                    id: btn.dataset.id,
                    code: btn.dataset.code,
                    name: btn.dataset.name,
                    credits: btn.dataset.credits,
                    programs: btn.dataset.programs,
                    prereqs: btn.dataset.prereqs,
                    desc: btn.dataset.desc
                });
            }
        }
    });

    // Modernized Outside Click Handler for Modals (Unified)
    window.addEventListener('click', (event) => {
        const courseModal = document.getElementById('courseModal');
        const editModal = document.getElementById('editAnnModal');

        if (event.target.classList.contains('modal')) {
            event.target.style.display = 'none';
            document.body.style.overflow = '';
        }

        // Compatibility with dashboard-specific logic
        if (event.target === courseModal && typeof closeModal === 'function') closeModal();
        if (event.target === editModal && typeof closeEditModal === 'function') closeEditModal();
    });

    // 4. Toast Notifications / Fade Alerts
    const alerts = document.querySelectorAll('.alert-success, .alert-info, .alert-success-msg');
    alerts.forEach(alert => {
        if (alert.style.display !== 'none') {
            setTimeout(() => {
                alert.style.opacity = '0';
                alert.style.transition = 'opacity 0.5s ease';
                setTimeout(() => alert.style.display = 'none', 500);
            }, 5000);
        }
    });

    // 5. Login/Register Tab Switching
    const tabBtns = document.querySelectorAll('.tab-btn');
    const loginForm = document.getElementById('login-form');
    const registerForm = document.getElementById('register-form');

    if (tabBtns.length > 0 && loginForm && registerForm) {
        tabBtns.forEach((btn, index) => {
            btn.addEventListener('click', () => {
                tabBtns.forEach(b => b.classList.remove('active'));
                btn.classList.add('active');

                if (index === 0) { // Login
                    loginForm.style.display = 'block';
                    registerForm.style.display = 'none';
                } else { // Register
                    loginForm.style.display = 'none';
                    registerForm.style.display = 'block';
                }
            });
        });
    }

    // 6. Registration Form Submission
    const registrationForm = document.getElementById('registrationForm');
    if (registrationForm) {
        registrationForm.addEventListener('submit', (e) => {
            const password = document.getElementById('reg-password').value;
            const confirmPassword = document.getElementById('reg-confirm-password').value;
            const alert = document.getElementById('register-alert');

            if (password !== confirmPassword) {
                e.preventDefault();
                alert.className = 'alert alert-error';
                alert.textContent = 'Passwords do not match!';
                alert.style.display = 'block';
                return;
            }
        });
    }

    // 7. Password Visibility Toggle
    const toggleBtns = document.querySelectorAll('.toggle-password');
    toggleBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const targetId = btn.getAttribute('data-target');
            const input = document.getElementById(targetId);

            if (input.type === 'password') {
                input.type = 'text';
                btn.classList.remove('fa-eye');
                btn.classList.add('fa-eye-slash');
            } else {
                input.type = 'password';
                btn.classList.remove('fa-eye-slash');
                btn.classList.add('fa-eye');
            }
        });
    });

    // 8. Multi-Select Checkboxes and Bulk Actions
    document.addEventListener('change', function (e) {
        if (e.target.classList.contains('select-all')) {
            const selectAll = e.target;
            const targetClass = selectAll.getAttribute('data-target');
            const container = selectAll.closest('.dashboard-content') || selectAll.closest('section') || document;
            const checkboxes = container.querySelectorAll('.' + targetClass);

            checkboxes.forEach(cb => {
                const tr = cb.closest('tr');
                if (tr && tr.style.display !== 'none') {
                    cb.checked = selectAll.checked;
                } else if (!tr) {
                    cb.checked = selectAll.checked;
                }
            });
            updateBulkActionsVisibility(container);
        }

        if (e.target.classList.contains('select-item')) {
            const container = e.target.closest('.dashboard-content') || e.target.closest('section') || document;
            updateBulkActionsVisibility(container);
        }
    });

    function updateBulkActionsVisibility(container) {
        if (!container) return;
        const root = (container === document) ? document : (container.closest('.dashboard-content') || container.closest('section') || container);
        const checkboxes = root.querySelectorAll('.select-item');
        const bulkActionDiv = root.querySelector('.bulk-actions');
        const countSpan = root.querySelector('.selected-count');

        let checkedCount = 0;
        checkboxes.forEach(cb => {
            if (cb.checked) checkedCount++;
        });

        if (bulkActionDiv) {
            bulkActionDiv.style.display = checkedCount > 0 ? 'block' : 'none';
        }
        if (countSpan) {
            countSpan.textContent = checkedCount;
        }
    }
});
