<?php
/**
 * Shared CTU-Daanbantayan Campus Academic College & Program Catalog.
 * Provides authoritative dropdown options, labels, and strict server-side validation.
 */

if (!defined('FIB_ACADEMIC_CATALOG_LOADED')) {
    define('FIB_ACADEMIC_CATALOG_LOADED', true);

    /**
     * Authoritative mapping of College / Department labels to valid Academic Programs.
     *
     * @return array<string, string[]>
     */
    function getAcademicCatalog(): array {
        return [
            'COTE – College of Technology' => [
                'BSIT',
                'BSHM',
                'BSIE',
                'BSFI',
                'BIT – Computer Technology',
                'BIT – Automotive',
                'BIT – Electronics',
            ],
            'COED – College of Education' => [
                'BSED – Mathematics',
                'BTLED',
                'BEED',
            ],
        ];
    }

    /**
     * Validate that a College / Department matches an official catalog entry.
     */
    function isValidCollegeDepartment(string $college): bool {
        $catalog = getAcademicCatalog();
        return isset($catalog[$college]);
    }

    /**
     * Validate that an Academic Program belongs to the given College / Department.
     */
    function isValidAcademicProgramForCollege(string $college, string $program): bool {
        $catalog = getAcademicCatalog();
        if (!isset($catalog[$college])) {
            return false;
        }
        return in_array($program, $catalog[$college], true);
    }

    /**
     * Render <option> tags for the College / Department <select>.
     */
    function renderCollegeDepartmentOptions(string $selectedCollege = '', bool $allowLegacyCurrent = false): string {
        $catalog = getAcademicCatalog();
        $html = '<option value="">Select College / Department</option>' . "\n";

        if ($allowLegacyCurrent && $selectedCollege !== '' && !isset($catalog[$selectedCollege])) {
            $esc = htmlspecialchars($selectedCollege, ENT_QUOTES, 'UTF-8');
            $html .= '<option value="' . $esc . '" selected data-legacy="1">' . $esc . '</option>' . "\n";
        }

        foreach ($catalog as $collegeName => $_programs) {
            $esc = htmlspecialchars($collegeName, ENT_QUOTES, 'UTF-8');
            $selected = ($selectedCollege === $collegeName) ? ' selected' : '';
            $html .= '<option value="' . $esc . '"' . $selected . '>' . $esc . '</option>' . "\n";
        }

        return $html;
    }

    /**
     * Render <option> tags for the dependent Academic Program <select>.
     */
    function renderAcademicProgramOptions(string $college = '', string $selectedProgram = '', bool $allowLegacyCurrent = false): string {
        $catalog = getAcademicCatalog();

        if ($college === '') {
            return '<option value="">Select your college first.</option>' . "\n";
        }

        if (!isset($catalog[$college])) {
            if ($allowLegacyCurrent) {
                $escProg = htmlspecialchars($selectedProgram, ENT_QUOTES, 'UTF-8');
                $label = $selectedProgram !== '' ? $escProg : 'Select Academic Program';
                $legacyAttr = $selectedProgram !== '' ? ' data-legacy="1" selected' : '';
                return '<option value="' . $escProg . '"' . $legacyAttr . '>' . $label . '</option>' . "\n";
            }
            return '<option value="">Select your college first.</option>' . "\n";
        }

        $html = '<option value="">Select Academic Program</option>' . "\n";
        $programs = $catalog[$college];

        if ($allowLegacyCurrent && $selectedProgram !== '' && !in_array($selectedProgram, $programs, true)) {
            $escLegacy = htmlspecialchars($selectedProgram, ENT_QUOTES, 'UTF-8');
            $html .= '<option value="' . $escLegacy . '" selected data-legacy="1">' . $escLegacy . '</option>' . "\n";
        }

        foreach ($programs as $programName) {
            $esc = htmlspecialchars($programName, ENT_QUOTES, 'UTF-8');
            $selected = ($selectedProgram === $programName) ? ' selected' : '';
            $html .= '<option value="' . $esc . '"' . $selected . '>' . $esc . '</option>' . "\n";
        }

        return $html;
    }

    /**
     * Format stored student academic classification consistently for profile summaries.
     */
    function formatAcademicClassification(?string $college, ?string $program, ?string $yearLevel = null): string {
        $parts = array_filter([
            trim((string)$college),
            trim((string)$program),
            trim((string)$yearLevel),
        ], static function (string $val): bool {
            return $val !== '';
        });

        return implode(' · ', $parts);
    }

    /**
     * Shared vanilla JS controller for dependent College / Department -> Academic Program selects.
     */
    function renderAcademicDependentScript(
        string $collegeSelectId = 'college_department',
        string $programSelectId = 'academic_program',
        bool $syncStudentRequired = false
    ): string {
        $catalogJson = json_encode(getAcademicCatalog(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $collegeIdJs = json_encode($collegeSelectId);
        $programIdJs = json_encode($programSelectId);
        $syncRequiredJs = $syncStudentRequired ? 'true' : 'false';

        return <<<JS
<script>
(function () {
    const ACADEMIC_CATALOG = {$catalogJson};
    const collegeSelect = document.getElementById({$collegeIdJs});
    const programSelect = document.getElementById({$programIdJs});
    const syncRequiredWithAccountType = {$syncRequiredJs};

    if (!collegeSelect || !programSelect) {
        return;
    }

    function isStudentModeActive() {
        if (!syncRequiredWithAccountType) {
            return true;
        }
        const checkedType = document.querySelector('input[name="user_type"]:checked');
        return !checkedType || checkedType.value === 'student';
    }

    window.syncAcademicProgramRequired = function () {
        const isStudent = isStudentModeActive();
        collegeSelect.required = isStudent;
        programSelect.required = isStudent && !programSelect.disabled;
    };

    function repopulateProgramsForCollege(selectedCollege) {
        programSelect.innerHTML = '';
        programSelect.value = '';

        const programs = Object.prototype.hasOwnProperty.call(ACADEMIC_CATALOG, selectedCollege)
            ? ACADEMIC_CATALOG[selectedCollege]
            : null;

        if (!programs || programs.length === 0) {
            const placeholderOpt = document.createElement('option');
            placeholderOpt.value = '';
            placeholderOpt.textContent = 'Select your college first.';
            programSelect.appendChild(placeholderOpt);
            programSelect.disabled = true;
        } else {
            const promptOpt = document.createElement('option');
            promptOpt.value = '';
            promptOpt.textContent = 'Select Academic Program';
            programSelect.appendChild(promptOpt);

            programs.forEach(function (programLabel) {
                const opt = document.createElement('option');
                opt.value = programLabel;
                opt.textContent = programLabel;
                programSelect.appendChild(opt);
            });
            programSelect.disabled = false;
        }

        window.syncAcademicProgramRequired();
    }

    collegeSelect.addEventListener('change', function () {
        repopulateProgramsForCollege(collegeSelect.value);
    });

    window.syncAcademicProgramRequired();
})();
</script>
JS;
    }
}
