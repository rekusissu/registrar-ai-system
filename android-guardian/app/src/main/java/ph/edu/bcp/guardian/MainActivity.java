package ph.edu.bcp.guardian;

import android.Manifest;
import android.app.Activity;
import android.app.NotificationManager;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.media.AudioDeviceInfo;
import android.media.AudioManager;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.provider.Settings;
import android.widget.Toast;
import android.webkit.CookieManager;
import android.webkit.PermissionRequest;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebBackForwardList;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.window.OnBackInvokedDispatcher;
import androidx.webkit.JavaScriptReplyProxy;
import androidx.webkit.WebViewCompat;
import androidx.webkit.WebViewFeature;
import com.google.firebase.FirebaseApp;
import com.google.firebase.messaging.FirebaseMessaging;
import org.json.JSONException;
import org.json.JSONObject;
import org.json.JSONTokener;
import java.util.ArrayList;
import java.util.Collections;
import java.util.List;

public final class MainActivity extends Activity {
    private static final int NOTIFICATION_PERMISSION = 1;
    private static final int MEDIA_PERMISSION = 2;
    private final Uri portal = Uri.parse(BuildConfig.PORTAL_URL);
    private WebView web;
    private GuardianShell shell;
    private String pageUrl = BuildConfig.PORTAL_URL;
    private JavaScriptReplyProxy bridge;
    private PermissionRequest pendingMedia;
    private String invitedCall;
    private String invitedAction;
    private Integer previousAudioMode;
    private boolean previousSpeaker;

    @Override public void onCreate(Bundle savedState) {
        super.onCreate(savedState);
        if (hasFirebase()) GuardianMessaging.ensureChannel(this);
        readCall(getIntent());
        web = new WebView(this);
        shell = new GuardianShell(this, web, () -> web.loadUrl(pageUrl));
        web.getSettings().setUserAgentString(web.getSettings().getUserAgentString() + " BCPGuardianApp/1 BCPGuardianShell/3");
        web.getSettings().setJavaScriptEnabled(true);
        web.getSettings().setDomStorageEnabled(true);
        web.getSettings().setAllowFileAccess(false);
        web.getSettings().setAllowContentAccess(false);
        web.getSettings().setMediaPlaybackRequiresUserGesture(false);
        CookieManager.getInstance().setAcceptThirdPartyCookies(web, false);
        web.setWebViewClient(new WebViewClient() {
            @Override public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri destination = request.getUrl();
                if (request.isForMainFrame() && request.hasGesture()
                        && "mailto:registrar@bestlink.edu.ph".equals(destination.toString())) {
                    try {
                        startActivity(new Intent(Intent.ACTION_SENDTO, destination));
                    } catch (ActivityNotFoundException ignored) {
                        Toast.makeText(MainActivity.this, "No email app is available.", Toast.LENGTH_SHORT).show();
                    }
                    return true;
                }
                if (request.isForMainFrame() && !isPortal(destination) && !isGuardianLogin(destination)) return true;
                return !sameOrigin(destination);
            }

            @Override public void onPageStarted(WebView view, String url, android.graphics.Bitmap icon) {
                resetAudioRoute();
                bridge = null;
                Uri destination = Uri.parse(url);
                if (!isPortal(destination) && !isGuardianLogin(destination)) return;
                pageUrl = url;
                shell.startLoading();
            }

            @Override public void doUpdateVisitedHistory(WebView view, String url, boolean reload) {
                Uri destination = Uri.parse(url);
                if (isPortal(destination) || isGuardianLogin(destination)) pageUrl = url;
            }

            @Override public void onPageCommitVisible(WebView view, String url) {
                if (url.equals(pageUrl)) shell.pageVisible();
            }

            @Override public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame() && request.getUrl().toString().equals(pageUrl)) {
                    shell.fail("Could not load the portal. Check your connection and try again.");
                }
            }

            @Override public void onReceivedHttpError(WebView view, WebResourceRequest request, WebResourceResponse response) {
                if (request.isForMainFrame() && request.getUrl().toString().equals(pageUrl)) {
                    shell.fail("The school portal is unavailable. Try again in a moment.");
                }
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override public void onPermissionRequest(PermissionRequest request) {
                runOnUiThread(() -> requestMedia(request));
            }

            @Override public void onPermissionRequestCanceled(PermissionRequest request) {
                if (pendingMedia == request) pendingMedia = null;
            }
        });
        if (WebViewFeature.isFeatureSupported(WebViewFeature.WEB_MESSAGE_LISTENER)) {
            String origin = portal.getScheme() + "://" + portal.getEncodedAuthority();
            WebViewCompat.addWebMessageListener(web, "GuardianAndroid", Collections.singleton(origin),
                (view, message, source, main, reply) -> {
                    if (!main || !sameOrigin(source) || !isPortal(Uri.parse(view.getUrl()))) return;
                    String command = message.getData();
                    if ("ready".equals(command)) {
                        bridge = reply;
                        sendAudioState(reply, true);
                        sendNotificationSettings(reply, true);
                        registerDevice();
                        sendInvitation();
                    } else if ("audio-state".equals(command)) {
                        sendAudioState(reply, true);
                    } else if ("audio-speaker".equals(command) || "audio-private".equals(command)) {
                        boolean speaker = "audio-speaker".equals(command);
                        boolean applied = setSpeakerRoute(speaker);
                        sendAudioState(reply, applied, applied ? speaker : null);
                    } else if ("audio-reset".equals(command)) {
                        resetAudioRoute();
                    } else if ("notification-settings".equals(command)) {
                        try {
                            startActivity(new Intent(Settings.ACTION_APP_NOTIFICATION_SETTINGS)
                                .putExtra(Settings.EXTRA_APP_PACKAGE, getPackageName()));
                        } catch (ActivityNotFoundException ignored) {
                            sendNotificationSettings(reply, false);
                        }
                    }
                });
        }
        shell.startLoading();
        web.loadUrl(pageUrl);
        if (Build.VERSION.SDK_INT >= 33) {
            getOnBackInvokedDispatcher().registerOnBackInvokedCallback(OnBackInvokedDispatcher.PRIORITY_DEFAULT, this::handleBack);
        }
        if (hasFirebase() && Build.VERSION.SDK_INT >= 33 && checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) {
            requestPermissions(new String[]{Manifest.permission.POST_NOTIFICATIONS}, NOTIFICATION_PERMISSION);
        }
    }

    @Override protected void onStart() {
        super.onStart();
        shell.startWatching();
    }

    @Override protected void onStop() {
        shell.stopWatching();
        super.onStop();
    }

    @Override @SuppressWarnings("deprecation") public void onBackPressed() {
        handleBack();
    }

    private void handleBack() {
        Uri current = Uri.parse(web.getUrl() == null ? pageUrl : web.getUrl());
        if (isPortal(current)) {
            web.evaluateJavascript("(() => {const call=document.querySelector('#gpCall[open]');"
                + "if (!call) return location.href;const minimize=document.getElementById('gpMinimize');"
                + "if (minimize && !minimize.hidden && !minimize.disabled) minimize.click();return true;})()", result -> {
                if (web == null || isFinishing() || result == null || "true".equals(result)) return;
                try {
                    Object value = new JSONTokener(result).nextValue();
                    if (value instanceof String) {
                        Uri activePage = Uri.parse((String) value);
                        if (isPortal(activePage)) backFromPortal(activePage);
                    }
                } catch (JSONException ignored) {}
            });
            return;
        }
        if (isGuardianLogin(current) && (current.getQueryParameter("activate") != null || current.getQueryParameter("recover") != null)) {
            web.loadUrl(current.buildUpon().clearQuery().appendQueryParameter("portal", "guardian").build().toString());
            return;
        }
        moveTaskToBack(false);
    }

    private void backFromPortal(Uri current) {
        String section = current.getFragment();
        if (section == null || section.isEmpty() || "overview".equals(section)) {
            moveTaskToBack(false);
            return;
        }
        WebBackForwardList history = web.copyBackForwardList();
        int previous = history.getCurrentIndex() - 1;
        if (previous >= 0) {
            Uri prior = Uri.parse(history.getItemAtIndex(previous).getUrl());
            if (isPortal(prior) && current.buildUpon().fragment(null).build().equals(prior.buildUpon().fragment(null).build())) {
                web.goBack();
                return;
            }
        }
        web.evaluateJavascript("location.replace('#overview')", null);
    }

    private boolean hasFirebase() {
        return !FirebaseApp.getApps(this).isEmpty();
    }

    @Override protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        readCall(intent);
        sendInvitation();
    }

    @Override protected void onResume() {
        super.onResume();
        if (bridge != null) {
            sendAudioState(bridge, true);
            sendNotificationSettings(bridge, true);
            registerDevice();
        }
    }

    private boolean sameOrigin(Uri uri) {
        return "https".equals(uri.getScheme()) && portal.getHost().equalsIgnoreCase(uri.getHost()) && port(uri) == port(portal);
    }

    private int port(Uri uri) { return uri.getPort() < 0 ? 443 : uri.getPort(); }
    private boolean isPortal(Uri uri) { return sameOrigin(uri) && portal.getPath().equals(uri.getPath()); }
    private boolean isGuardianLogin(Uri uri) {
        String path = portal.getPath();
        String login = path.substring(0, path.lastIndexOf('/') + 1) + "login.php";
        return sameOrigin(uri) && login.equals(uri.getPath()) && "guardian".equals(uri.getQueryParameter("portal"));
    }

    private void sendNotificationSettings(JavaScriptReplyProxy reply, boolean opened) {
        try {
            reply.postMessage(new JSONObject().put("notificationSettings", true)
                .put("enabled", hasFirebase() && GuardianMessaging.callNotificationsAllowed(this))
                .put("supported", hasFirebase()).put("opened", opened).toString());
        } catch (JSONException ignored) {}
    }

    @SuppressWarnings("deprecation")
    private boolean isSpeakerRouted(AudioManager audio) {
        if (Build.VERSION.SDK_INT >= 31) {
            AudioDeviceInfo device = audio.getCommunicationDevice();
            return device != null && device.getType() == AudioDeviceInfo.TYPE_BUILTIN_SPEAKER;
        }
        return audio.isSpeakerphoneOn();
    }

    private void sendAudioState(JavaScriptReplyProxy reply, boolean ok) {
        sendAudioState(reply, ok, null);
    }

    private void sendAudioState(JavaScriptReplyProxy reply, boolean ok, Boolean selectedSpeaker) {
        AudioManager audio = getSystemService(AudioManager.class);
        try {
            reply.postMessage(new JSONObject().put("audioControl", true)
                .put("speaker", selectedSpeaker != null ? selectedSpeaker : isSpeakerRouted(audio)).put("ok", ok).toString());
        } catch (JSONException ignored) {}
    }

    @SuppressWarnings("deprecation")
    private boolean setSpeakerRoute(boolean speaker) {
        AudioManager audio = getSystemService(AudioManager.class);
        int mode = audio.getMode();
        if (mode == AudioManager.MODE_IN_CALL || mode == AudioManager.MODE_RINGTONE) return false;
        AudioDeviceInfo target = null;
        if (Build.VERSION.SDK_INT >= 31) {
            int type = speaker ? AudioDeviceInfo.TYPE_BUILTIN_SPEAKER : AudioDeviceInfo.TYPE_BUILTIN_EARPIECE;
            for (AudioDeviceInfo device : audio.getAvailableCommunicationDevices()) {
                if (device.getType() == type) {
                    target = device;
                    break;
                }
            }
            if (target == null && speaker) return false;
        }
        boolean hadOverride = previousAudioMode != null;
        if (!hadOverride) {
            previousAudioMode = mode;
            previousSpeaker = isSpeakerRouted(audio);
        }
        try {
            audio.setMode(AudioManager.MODE_IN_COMMUNICATION);
            if (Build.VERSION.SDK_INT >= 31) {
                if (target != null) {
                    if (audio.setCommunicationDevice(target)) return true;
                    if (!hadOverride) resetAudioRoute();
                    return false;
                }
                audio.clearCommunicationDevice();
                return !isSpeakerRouted(audio);
            }
            audio.setSpeakerphoneOn(speaker);
            return audio.isSpeakerphoneOn() == speaker;
        } catch (IllegalArgumentException | SecurityException failure) {
            if (!hadOverride) resetAudioRoute();
            return false;
        }
    }

    @SuppressWarnings("deprecation")
    private void resetAudioRoute() {
        if (previousAudioMode == null) return;
        AudioManager audio = getSystemService(AudioManager.class);
        int savedMode = previousAudioMode;
        previousAudioMode = null;
        try {
            if (Build.VERSION.SDK_INT >= 31) audio.clearCommunicationDevice();
            else audio.setSpeakerphoneOn(previousSpeaker);
            if (audio.getMode() == AudioManager.MODE_IN_COMMUNICATION) audio.setMode(savedMode);
        } catch (SecurityException ignored) {}
    }

    private void readCall(Intent intent) {
        String id = intent.getStringExtra("call");
        if (id != null && id.matches("[0-9a-f]{32}")) {
            invitedCall = id;
            invitedAction = intent.getStringExtra("call_action");
            getSystemService(NotificationManager.class).cancel(id, 1);
        }
    }

    private void sendInvitation() {
        if (bridge == null || invitedCall == null) return;
        try {
            bridge.postMessage(new JSONObject().put("call", invitedCall)
                .put("decline", "decline".equals(invitedAction)).put("answer", "answer".equals(invitedAction)).toString());
        } catch (JSONException ignored) {}
        invitedCall = null;
        invitedAction = null;
    }

    private void registerDevice() {
        if (!hasFirebase() || !getSystemService(NotificationManager.class).areNotificationsEnabled()) return;
        JavaScriptReplyProxy target = bridge;
        if (target == null) return;
        FirebaseMessaging.getInstance().getToken().addOnSuccessListener(token -> {
            if (bridge != target) return;
            try { target.postMessage(new JSONObject().put("token", token).toString()); } catch (JSONException ignored) {}
        });
    }

    private String androidPermission(String resource) {
        if (PermissionRequest.RESOURCE_AUDIO_CAPTURE.equals(resource)) return Manifest.permission.RECORD_AUDIO;
        if (PermissionRequest.RESOURCE_VIDEO_CAPTURE.equals(resource)) return Manifest.permission.CAMERA;
        return null;
    }

    private void requestMedia(PermissionRequest request) {
        if (!sameOrigin(request.getOrigin()) || !isPortal(Uri.parse(web.getUrl())) || pendingMedia != null) {
            request.deny();
            return;
        }
        List<String> needed = new ArrayList<>();
        for (String resource : request.getResources()) {
            String permission = androidPermission(resource);
            if (permission == null) {
                request.deny();
                return;
            }
            if (checkSelfPermission(permission) != PackageManager.PERMISSION_GRANTED) needed.add(permission);
        }
        if (needed.isEmpty()) request.grant(request.getResources());
        else {
            pendingMedia = request;
            requestPermissions(needed.toArray(new String[0]), MEDIA_PERMISSION);
        }
    }

    @Override public void onRequestPermissionsResult(int requestCode, String[] permissions, int[] results) {
        super.onRequestPermissionsResult(requestCode, permissions, results);
        if (requestCode == NOTIFICATION_PERMISSION) registerDevice();
        if (requestCode != MEDIA_PERMISSION || pendingMedia == null) return;
        PermissionRequest request = pendingMedia;
        pendingMedia = null;
        for (String resource : request.getResources()) {
            if (checkSelfPermission(androidPermission(resource)) != PackageManager.PERMISSION_GRANTED) {
                request.deny();
                return;
            }
        }
        if (!isPortal(Uri.parse(web.getUrl()))) request.deny();
        else request.grant(request.getResources());
    }

    @Override protected void onDestroy() {
        super.onDestroy();
        shell.dispose();
        resetAudioRoute();
        bridge = null;
        if (pendingMedia != null) pendingMedia.deny();
        if (web != null) {
            web.destroy();
            web = null;
        }
    }
}
