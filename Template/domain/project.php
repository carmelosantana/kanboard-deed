<?php
$options = count($projects) === 1 ? $projects : ['' => t('Select a project')] + $projects;
?>
<?= $this->form->label(t('Project'), 'project_id') ?>
<?= $this->form->select('project_id', $options, ['project_id' => $projectId], [], ['required', 'aria-describedby="deed-project-hint"']) ?>
<p id="deed-project-hint"><?= t('Renewal tasks go to this project.') ?></p>
