<div class="mrhba-account-container">
    <h2>Login to your account</h2>
    <?php if (isset($_GET['login']) && $_GET['login'] == 'failed'): ?>
        <div class="error">Invalid email or password.</div>
    <?php endif; ?>
    <form method="post" action="<?php echo wp_login_url(); ?>">
        <p><label>Email</label><input type="email" name="log" required></p>
        <p><label>Password</label><input type="password" name="pwd" required></p>
        <input type="hidden" name="redirect_to" value="<?php echo home_url('/my-reservations/'); ?>">
        <button type="submit">Login</button>
    </form>
    <p><a href="<?php echo home_url('/my-account/'); ?>">Create an account</a></p>
</div>
