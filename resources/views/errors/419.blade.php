@include('errors.page', [
  'code' => 419,
  'heading' => 'This page expired',
  'message' => 'Your session ended or you logged in as another user in another tab. '
      . 'Go back, refresh the page, and try again.',
])
