package ph.edu.bcp.guardian;

import android.Manifest;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.Context;
import android.content.Intent;
import android.content.pm.PackageManager;
import android.media.AudioAttributes;
import android.media.RingtoneManager;
import android.os.Build;
import androidx.core.app.NotificationCompat;
import androidx.core.app.Person;
import com.google.firebase.messaging.FirebaseMessagingService;
import com.google.firebase.messaging.RemoteMessage;
import java.util.Map;

public final class GuardianMessaging extends FirebaseMessagingService {
    private static final String CHANNEL = "guardian-incoming-calls";

    static void ensureChannel(Context context) {
        NotificationManager manager = context.getSystemService(NotificationManager.class);
        NotificationChannel channel = new NotificationChannel(CHANNEL, "Registrar incoming calls", NotificationManager.IMPORTANCE_HIGH);
        channel.enableVibration(true);
        channel.setSound(RingtoneManager.getDefaultUri(RingtoneManager.TYPE_RINGTONE),
            new AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_NOTIFICATION_RINGTONE).build());
        manager.createNotificationChannel(channel);
    }

    static boolean callNotificationsAllowed(Context context) {
        NotificationManager manager = context.getSystemService(NotificationManager.class);
        NotificationChannel channel = manager.getNotificationChannel(CHANNEL);
        return manager.areNotificationsEnabled() && channel != null && channel.getImportance() != NotificationManager.IMPORTANCE_NONE;
    }

    @Override public void onMessageReceived(RemoteMessage message) {
        Map<String, String> data = message.getData();
        String call = data.get("call");
        if (!"guardian_call".equals(data.get("type")) || call == null || !call.matches("[0-9a-f]{32}")) return;
        long remaining;
        try {
            remaining = Long.parseLong(data.get("expires")) * 1000L - System.currentTimeMillis();
        } catch (NumberFormatException ignored) {
            return;
        }
        if (remaining <= 0 || remaining > 60000) return;
        if (Build.VERSION.SDK_INT >= 33 && checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) return;
        NotificationManager manager = getSystemService(NotificationManager.class);
        ensureChannel(this);
        Person registrar = new Person.Builder().setName("BCP Registrar").setImportant(true).build();
        NotificationCompat.Builder alert = new NotificationCompat.Builder(this, CHANNEL)
            .setSmallIcon(R.drawable.ic_phone)
            .setContentTitle("Incoming call from the Registrar")
            .setContentText("video".equals(data.get("mode")) ? "Video call" : "Voice call")
            .setCategory(NotificationCompat.CATEGORY_CALL)
            .setVisibility(NotificationCompat.VISIBILITY_PRIVATE)
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setContentIntent(callAction(call, "open"))
            .setTimeoutAfter(remaining)
            .setStyle(NotificationCompat.CallStyle.forIncomingCall(registrar, callAction(call, "decline"), callAction(call, "answer")));
        manager.notify(call, 1, alert.build());
    }

    private PendingIntent callAction(String call, String action) {
        Intent intent = new Intent(this, MainActivity.class)
            .setAction("ph.edu.bcp.guardian." + action + "." + call)
            .putExtra("call", call).putExtra("call_action", action)
            .addFlags(Intent.FLAG_ACTIVITY_CLEAR_TOP | Intent.FLAG_ACTIVITY_SINGLE_TOP);
        return PendingIntent.getActivity(this, 0, intent, PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT);
    }
}
