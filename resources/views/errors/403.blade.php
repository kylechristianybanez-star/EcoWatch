@php
  $defaultMessage = 'This page or action belongs to another role. '
      . 'This often happens when you logged in as a different user in another tab of the same browser. '
      . 'Log out and log in with the right account, or go back to your own dashboard.';
  $customMessage = '';
  if (isset($exception)) {
      $customMessage = trim($exception->getMessage());
  }
  $fullMessage = $defaultMessage;
  if ($customMessage !== '') {
      $fullMessage = $customMessage . ' ' . $defaultMessage;
  }
@endphp
@include('errors.page', [
  'code' => 403,
  'heading' => 'You cannot do this with this account',
  'message' => $fullMessage,
])
