<p>Click the link to reset your password:</p>
<a href="{{ url('/api/reset-password?token=' . $token . '&email=' . urlencode($email)) }}">Reset Password</a>
