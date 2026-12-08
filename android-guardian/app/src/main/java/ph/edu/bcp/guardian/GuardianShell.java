package ph.edu.bcp.guardian;

import android.app.Activity;
import android.content.res.ColorStateList;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.net.ConnectivityManager;
import android.net.Network;
import android.net.NetworkCapabilities;
import android.os.Handler;
import android.os.Looper;
import android.view.Gravity;
import android.view.View;
import android.view.Window;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.webkit.WebView;
import androidx.core.graphics.Insets;
import androidx.core.view.ViewCompat;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsCompat;

final class GuardianShell {
    private static final int BLUE = 0xff0848ad;
    private static final int INK = 0xff10284e;
    private static final int SURFACE = 0xfff5f8fd;
    private final Activity activity;
    private final WebView web;
    private final TextView connection;
    private final LinearLayout overlay;
    private final TextView message;
    private final LinearLayout skeleton;
    private final Button retry;
    private final Handler handler = new Handler(Looper.getMainLooper());
    private final ConnectivityManager network;
    private final Runnable checkConnection = this::updateConnection;
    private boolean watching;
    private boolean loading;
    private final Runnable showLoading = () -> showOverlay("Loading Guardian Portal…", true);
    private final Runnable timeout;
    private final ConnectivityManager.NetworkCallback callback = new ConnectivityManager.NetworkCallback() {
        @Override public void onAvailable(Network active) { queueConnectionCheck(); }
        @Override public void onLost(Network lost) { queueConnectionCheck(); }
        @Override public void onCapabilitiesChanged(Network active, NetworkCapabilities capabilities) { queueConnectionCheck(); }
    };

    GuardianShell(Activity activity, WebView web, Runnable retryPage) {
        this.activity = activity;
        this.web = web;
        network = activity.getSystemService(ConnectivityManager.class);
        LinearLayout root = new LinearLayout(activity);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setBackgroundColor(SURFACE);
        View statusArea = new View(activity);
        statusArea.setBackgroundColor(0xff102b55);
        root.addView(statusArea, new LinearLayout.LayoutParams(-1, 0));

        connection = new TextView(activity);
        connection.setText("Offline · New information and calls are unavailable");
        connection.setTextColor(0xff653d07);
        connection.setBackgroundColor(0xffffedcb);
        connection.setPadding(dp(14), dp(9), dp(14), dp(9));
        connection.setAccessibilityLiveRegion(View.ACCESSIBILITY_LIVE_REGION_POLITE);
        connection.setVisibility(View.GONE);
        root.addView(connection);

        FrameLayout content = new FrameLayout(activity);
        root.addView(content, new LinearLayout.LayoutParams(-1, 0, 1));
        web.setBackgroundColor(SURFACE);
        content.addView(web, new FrameLayout.LayoutParams(-1, -1));

        overlay = new LinearLayout(activity);
        overlay.setOrientation(LinearLayout.VERTICAL);
        overlay.setGravity(Gravity.CENTER);
        overlay.setPadding(dp(24), dp(16), dp(24), dp(16));
        overlay.setBackgroundColor(SURFACE);
        overlay.setClickable(true);
        overlay.setVisibility(View.GONE);
        content.addView(overlay, new FrameLayout.LayoutParams(-1, -1));

        ImageView crest = new ImageView(activity);
        crest.setImageResource(R.drawable.bcp_crest);
        crest.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO);
        overlay.addView(crest, new LinearLayout.LayoutParams(dp(56), dp(60)));
        message = new TextView(activity);
        message.setTextColor(INK);
        message.setTextSize(17);
        message.setTypeface(null, Typeface.BOLD);
        message.setGravity(Gravity.CENTER);
        message.setPadding(0, dp(14), 0, dp(14));
        message.setAccessibilityLiveRegion(View.ACCESSIBILITY_LIVE_REGION_POLITE);
        overlay.addView(message);

        skeleton = new LinearLayout(activity);
        skeleton.setOrientation(LinearLayout.VERTICAL);
        skeleton.setGravity(Gravity.CENTER);
        skeleton.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS);
        addPlaceholder(236, 40);
        addPlaceholder(176, 12);
        addPlaceholder(212, 12);
        ProgressBar progress = new ProgressBar(activity, null, android.R.attr.progressBarStyleHorizontal);
        progress.setIndeterminate(true);
        progress.setIndeterminateTintList(ColorStateList.valueOf(BLUE));
        skeleton.addView(progress, new LinearLayout.LayoutParams(dp(148), dp(12)));
        overlay.addView(skeleton);

        retry = new Button(activity);
        retry.setText("Try again");
        retry.setMinimumHeight(dp(48));
        retry.setOnClickListener(view -> retryPage.run());
        overlay.addView(retry);
        timeout = () -> {
            if (!loading) return;
            fail(online() ? "The portal is taking too long to load." : "You’re offline. Reconnect and try again.");
            web.stopLoading();
        };

        Window window = activity.getWindow();
        WindowCompat.setDecorFitsSystemWindows(window, false);
        window.setStatusBarColor(Color.TRANSPARENT);
        window.setNavigationBarColor(Color.TRANSPARENT);
        WindowCompat.getInsetsController(window, root).setAppearanceLightStatusBars(false);
        WindowCompat.getInsetsController(window, root).setAppearanceLightNavigationBars(true);
        ViewCompat.setOnApplyWindowInsetsListener(root, (view, insets) -> {
            Insets bars = insets.getInsets(WindowInsetsCompat.Type.systemBars() | WindowInsetsCompat.Type.displayCutout());
            Insets keyboard = insets.getInsets(WindowInsetsCompat.Type.ime());
            LinearLayout.LayoutParams params = (LinearLayout.LayoutParams) statusArea.getLayoutParams();
            if (params.height != bars.top) {
                params.height = bars.top;
                statusArea.setLayoutParams(params);
            }
            root.setPadding(bars.left, 0, bars.right, Math.max(bars.bottom, keyboard.bottom));
            return insets;
        });
        activity.setContentView(root);
        ViewCompat.requestApplyInsets(root);
    }

    private int dp(int value) {
        return Math.round(value * activity.getResources().getDisplayMetrics().density);
    }

    private void addPlaceholder(int width, int height) {
        View block = new View(activity);
        GradientDrawable background = new GradientDrawable();
        background.setColor(0xffdae6f7);
        background.setCornerRadius(dp(8));
        block.setBackground(background);
        LinearLayout.LayoutParams params = new LinearLayout.LayoutParams(dp(width), dp(height));
        params.bottomMargin = dp(9);
        skeleton.addView(block, params);
    }

    void startLoading() {
        loading = true;
        handler.removeCallbacks(showLoading);
        handler.removeCallbacks(timeout);
        if (overlay.getVisibility() == View.VISIBLE) showLoading.run();
        else handler.postDelayed(showLoading, 140);
        handler.postDelayed(timeout, 20000);
    }

    void pageVisible() {
        if (!loading) return;
        stopLoading();
        overlay.setVisibility(View.GONE);
        web.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_AUTO);
    }

    void fail(String reason) {
        stopLoading();
        showOverlay(reason, false);
    }

    private void stopLoading() {
        loading = false;
        handler.removeCallbacks(showLoading);
        handler.removeCallbacks(timeout);
    }

    private void showOverlay(String text, boolean busy) {
        message.setText(text);
        skeleton.setVisibility(busy ? View.VISIBLE : View.GONE);
        retry.setVisibility(busy ? View.GONE : View.VISIBLE);
        overlay.setVisibility(View.VISIBLE);
        web.setImportantForAccessibility(View.IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS);
    }

    private boolean online() {
        NetworkCapabilities capabilities = network.getNetworkCapabilities(network.getActiveNetwork());
        return capabilities != null && capabilities.hasCapability(NetworkCapabilities.NET_CAPABILITY_VALIDATED);
    }

    private void updateConnection() {
        connection.setVisibility(online() ? View.GONE : View.VISIBLE);
    }

    private void queueConnectionCheck() {
        handler.removeCallbacks(checkConnection);
        handler.postDelayed(checkConnection, 400);
    }

    void startWatching() {
        updateConnection();
        if (watching) return;
        network.registerDefaultNetworkCallback(callback);
        watching = true;
    }

    void stopWatching() {
        if (watching) network.unregisterNetworkCallback(callback);
        watching = false;
        handler.removeCallbacks(checkConnection);
    }

    void dispose() {
        stopWatching();
        handler.removeCallbacksAndMessages(null);
    }
}
