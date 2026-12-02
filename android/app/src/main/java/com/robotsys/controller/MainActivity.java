package com.robotsys.controller;

import android.app.Activity;
import android.app.AlertDialog;
import android.content.SharedPreferences;
import android.content.pm.ActivityInfo;
import android.content.res.Configuration;
import android.graphics.Bitmap;
import android.graphics.BitmapFactory;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.text.InputType;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.HapticFeedbackConstants;
import android.view.MotionEvent;
import android.view.View;
import android.view.ViewGroup;
import android.widget.Button;
import android.widget.EditText;
import android.widget.FrameLayout;
import android.widget.ImageView;
import android.widget.LinearLayout;
import android.widget.ScrollView;
import android.widget.TextView;

import org.json.JSONObject;

import java.io.BufferedReader;
import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.List;
import java.util.Locale;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;
import java.util.concurrent.atomic.AtomicBoolean;

public class MainActivity extends Activity {
    private static final String PREFS_NAME = "robotsys_native_prefs";
    private static final String KEY_BASE_URL = "base_url";
    private static final String KEY_DIRECT_URL = "direct_url";
    private static final String KEY_CAMERA_URL = "camera_url";
    private static final String KEY_TOKEN = "sanctum_token";
    private static final String KEY_USER_NAME = "user_name";
    private static final String KEY_USER_EMAIL = "user_email";
    private static final String KEY_LAST_EMAIL = "last_email";
    private static final String KEY_ROBOT_ID = "robot_id";

    private static final String DEFAULT_DIRECT_URL = "http://192.168.4.1";
    private static final String DEFAULT_CAMERA_URL = "http://192.168.4.2";
    private static final long POLL_INTERVAL_MS = 5000L;
    private static final long CAMERA_FRAME_DELAY_MS = 250L;
    private static final int MAX_CAMERA_BYTES = 4 * 1024 * 1024;

    private final ExecutorService executor = Executors.newCachedThreadPool();
    private final Handler mainHandler = new Handler(Looper.getMainLooper());
    private final AtomicBoolean cameraFetchInFlight = new AtomicBoolean(false);
    private SharedPreferences prefs;

    private LinearLayout topHeaderBar;
    private TextView headerSubtitle;
    private Button headerRotateBtn;
    private Button headerSyncBtn;
    private TextView statusBanner;
    private Runnable hideBannerRunnable;

    private View loginScreen;
    private EditText loginServerInput;
    private EditText loginEmailInput;
    private EditText loginPasswordInput;
    private Button togglePasswordBtn;
    private boolean passwordVisible = false;
    private TextView emailErrorText;
    private TextView passwordErrorText;
    private Button loginSubmitBtn;

    private LinearLayout mainShell;
    private View tabControllerView;
    private View tabCameraView;
    private View tabSettingsView;
    private Button navControllerBtn;
    private Button navCameraBtn;
    private Button navSettingsBtn;
    private LinearLayout bottomNavBar;

    // Controller deck responsive containers
    private LinearLayout controllerScrollContent;
    private LinearLayout hudCard;
    private LinearLayout hudMetricsRow;
    private LinearLayout controllerDecksContainer;
    private LinearLayout wheelDeckCard;
    private LinearLayout armDeckCard;
    private LinearLayout modeTrackView;
    private LinearLayout dpadContainerBox;
    private LinearLayout dpadRowMid;
    private LinearLayout dpadRowBottom;
    private Button modeAutoBtn;
    private Button modeManualBtn;
    private final List<Button> dpadButtons = new ArrayList<>();
    private final List<LinearLayout> armRows = new ArrayList<>();
    private final List<Button> armActionButtons = new ArrayList<>();
    private boolean isAutoMode = false;

    // Telemetry HUD (synced with web: Pickup Success + Reference Load + Bin Levels + Reset Bins)
    private TextView telemetryRobotText;
    private TextView telemetryStatusPill;
    private TextView telemetrySuccessText;
    private View successBarFill;
    private TextView telemetryLoadChip;
    private TextView telemetryPlasticBinText;
    private TextView telemetryGeneralBinText;
    private TextView telemetryUpdatedText;
    private TextView directStatusText;

    // Live Robot Camera tab views
    private LinearLayout cameraSplitContainer;
    private LinearLayout cameraViewportCard;
    private LinearLayout cameraControlCard;
    private FrameLayout cameraFrameContainer;
    private ImageView cameraPreviewImage;
    private TextView cameraPlaceholderText;
    private TextView cameraLivePill;
    private TextView cameraMetaText;
    private Button cameraToggleBtn;
    private Button cameraSnapBtn;
    private TextView cameraActionStatusText;
    private volatile boolean cameraLiveEnabled = false;
    private long lastCameraFrameTimestamp = 0L;

    // Settings views
    private TextView accountNameText;
    private TextView accountEmailText;
    private EditText settingsApiUrlInput;
    private EditText settingsDirectUrlInput;
    private EditText settingsCameraUrlInput;
    private EditText settingsRobotIdInput;
    private TextView directTestResultText;
    private TextView cameraTestResultText;

    private int activeTabIndex = 0;

    private final Runnable autoPollRunnable = new Runnable() {
        @Override
        public void run() {
            if (isAuthenticated()) {
                fetchStatus(false);
                mainHandler.postDelayed(this, POLL_INTERVAL_MS);
            }
        }
    };

    private final Runnable cameraLoopRunnable = new Runnable() {
        @Override
        public void run() {
            if (isAuthenticated() && activeTabIndex == 1 && cameraLiveEnabled) {
                fetchCameraFrame(true);
            }
        }
    };

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        prefs = getSharedPreferences(PREFS_NAME, MODE_PRIVATE);

        getWindow().setStatusBarColor(Color.parseColor("#042F24"));
        getWindow().setNavigationBarColor(Color.parseColor("#0B1412"));

        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setFitsSystemWindows(true);
        root.setBackgroundColor(Color.parseColor("#0B1412"));

        topHeaderBar = buildTopHeader();
        root.addView(topHeaderBar, new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT));

        statusBanner = new TextView(this);
        statusBanner.setPadding(dp(16), dp(9), dp(16), dp(9));
        statusBanner.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        statusBanner.setVisibility(View.GONE);
        statusBanner.setOnClickListener(v -> statusBanner.setVisibility(View.GONE));
        root.addView(statusBanner, new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT));

        FrameLayout bodyFrame = new FrameLayout(this);
        loginScreen = buildLoginScreen();
        mainShell = buildAuthenticatedShell();

        bodyFrame.addView(loginScreen, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        bodyFrame.addView(mainShell, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));

        root.addView(bodyFrame, new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, 0, 1f));

        setContentView(root);
        applyOrientationLayout(isLandscape());
        refreshAuthState();
    }

    @Override
    public void onConfigurationChanged(Configuration newConfig) {
        super.onConfigurationChanged(newConfig);
        applyOrientationLayout(newConfig.orientation == Configuration.ORIENTATION_LANDSCAPE);
    }

    private boolean isLandscape() {
        return getResources().getConfiguration().orientation == Configuration.ORIENTATION_LANDSCAPE;
    }

    private void applyOrientationLayout(boolean landscape) {
        if (topHeaderBar != null) {
            topHeaderBar.setPadding(dp(14), dp(landscape ? 5 : 12), dp(14), dp(landscape ? 5 : 12));
        }
        if (headerRotateBtn != null) {
            headerRotateBtn.setText(landscape ? "Portrait" : "Landscape");
        }
        if (telemetryUpdatedText != null) {
            telemetryUpdatedText.setVisibility(landscape ? View.GONE : View.VISIBLE);
        }
        if (bottomNavBar != null) {
            bottomNavBar.setPadding(dp(12), dp(landscape ? 4 : 8), dp(12), dp(landscape ? 4 : 10));
        }
        int navH = dp(landscape ? 32 : 40);
        for (Button navBtn : new Button[]{navControllerBtn, navCameraBtn, navSettingsBtn}) {
            if (navBtn != null && navBtn.getLayoutParams() instanceof LinearLayout.LayoutParams) {
                LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) navBtn.getLayoutParams();
                lp.height = navH;
                navBtn.setLayoutParams(lp);
            }
        }
        if (controllerScrollContent != null) {
            controllerScrollContent.setPadding(dp(12), dp(landscape ? 6 : 10), dp(12), dp(landscape ? 6 : 14));
        }
        if (hudCard != null) {
            hudCard.setPadding(dp(12), dp(landscape ? 7 : 10), dp(12), dp(landscape ? 7 : 10));
        }
        if (hudMetricsRow != null && hudMetricsRow.getLayoutParams() instanceof LinearLayout.LayoutParams) {
            LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) hudMetricsRow.getLayoutParams();
            lp.topMargin = dp(landscape ? 4 : 8);
            hudMetricsRow.setLayoutParams(lp);
        }
        if (controllerDecksContainer != null && wheelDeckCard != null && armDeckCard != null) {
            controllerDecksContainer.setOrientation(landscape ? LinearLayout.HORIZONTAL : LinearLayout.VERTICAL);
            if (controllerDecksContainer.getLayoutParams() instanceof LinearLayout.LayoutParams) {
                LinearLayout.LayoutParams dLp = (LinearLayout.LayoutParams) controllerDecksContainer.getLayoutParams();
                dLp.topMargin = dp(landscape ? 6 : 10);
                controllerDecksContainer.setLayoutParams(dLp);
            }

            int deckPad = dp(landscape ? 8 : 12);
            wheelDeckCard.setPadding(deckPad, deckPad, deckPad, deckPad);
            armDeckCard.setPadding(deckPad, deckPad, deckPad, deckPad);

            LinearLayout.LayoutParams leftLp;
            LinearLayout.LayoutParams rightLp;
            if (landscape) {
                leftLp = new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f);
                leftLp.rightMargin = dp(6);
                rightLp = new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f);
                rightLp.leftMargin = dp(6);
            } else {
                leftLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT);
                rightLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT);
                rightLp.topMargin = dp(10);
            }
            wheelDeckCard.setLayoutParams(leftLp);
            armDeckCard.setLayoutParams(rightLp);
        }
        if (modeTrackView != null && modeTrackView.getLayoutParams() instanceof LinearLayout.LayoutParams) {
            LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) modeTrackView.getLayoutParams();
            lp.topMargin = dp(landscape ? 5 : 10);
            modeTrackView.setLayoutParams(lp);
        }
        int modeH = dp(landscape ? 34 : 40);
        for (Button mb : new Button[]{modeAutoBtn, modeManualBtn}) {
            if (mb != null && mb.getLayoutParams() instanceof LinearLayout.LayoutParams) {
                LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) mb.getLayoutParams();
                lp.height = modeH;
                mb.setLayoutParams(lp);
            }
        }
        if (dpadContainerBox != null) {
            int padBoxPad = dp(landscape ? 6 : 10);
            dpadContainerBox.setPadding(padBoxPad, padBoxPad, padBoxPad, padBoxPad);
            if (dpadContainerBox.getLayoutParams() instanceof LinearLayout.LayoutParams) {
                LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) dpadContainerBox.getLayoutParams();
                lp.topMargin = dp(landscape ? 5 : 10);
                dpadContainerBox.setLayoutParams(lp);
            }
        }
        int dpadGap = dp(landscape ? 4 : 8);
        for (LinearLayout dr : new LinearLayout[]{dpadRowMid, dpadRowBottom}) {
            if (dr != null && dr.getLayoutParams() instanceof LinearLayout.LayoutParams) {
                LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) dr.getLayoutParams();
                lp.topMargin = dpadGap;
                dr.setLayoutParams(lp);
            }
        }
        int dpadH = dp(landscape ? 40 : 56);
        for (Button db : dpadButtons) {
            if (db != null && db.getLayoutParams() instanceof LinearLayout.LayoutParams) {
                LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) db.getLayoutParams();
                lp.height = dpadH;
                db.setLayoutParams(lp);
            }
        }
        for (int i = 0; i < armRows.size(); i++) {
            LinearLayout ar = armRows.get(i);
            if (ar != null && ar.getLayoutParams() instanceof LinearLayout.LayoutParams) {
                LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) ar.getLayoutParams();
                lp.topMargin = dp(landscape ? (i == 0 ? 5 : 4) : (i == 0 ? 10 : 8));
                ar.setLayoutParams(lp);
            }
        }
        int armH = dp(landscape ? 34 : 46);
        for (Button ab : armActionButtons) {
            if (ab != null && ab.getLayoutParams() instanceof LinearLayout.LayoutParams) {
                LinearLayout.LayoutParams lp = (LinearLayout.LayoutParams) ab.getLayoutParams();
                lp.height = armH;
                ab.setLayoutParams(lp);
            }
        }
        if (cameraSplitContainer != null && cameraViewportCard != null && cameraControlCard != null) {
            cameraSplitContainer.setOrientation(landscape ? LinearLayout.HORIZONTAL : LinearLayout.VERTICAL);

            LinearLayout.LayoutParams vpLp;
            LinearLayout.LayoutParams ctrlLp;
            if (landscape) {
                vpLp = new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1.35f);
                vpLp.rightMargin = dp(6);
                ctrlLp = new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 0.9f);
                ctrlLp.leftMargin = dp(6);
            } else {
                vpLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT);
                ctrlLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT);
                ctrlLp.topMargin = dp(10);
            }
            cameraViewportCard.setLayoutParams(vpLp);
            cameraControlCard.setLayoutParams(ctrlLp);

            if (cameraFrameContainer != null) {
                LinearLayout.LayoutParams frameLp = (LinearLayout.LayoutParams) cameraFrameContainer.getLayoutParams();
                if (frameLp != null) {
                    frameLp.height = dp(landscape ? 175 : 250);
                    cameraFrameContainer.setLayoutParams(frameLp);
                }
            }
        }
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (isAuthenticated()) {
            startAutoPolling();
            if (activeTabIndex == 1 && cameraLiveEnabled) {
                mainHandler.removeCallbacks(cameraLoopRunnable);
                mainHandler.post(cameraLoopRunnable);
            }
        }
    }

    @Override
    protected void onPause() {
        super.onPause();
        stopAutoPolling();
        mainHandler.removeCallbacks(cameraLoopRunnable);
    }

    @Override
    protected void onDestroy() {
        super.onDestroy();
        stopAutoPolling();
        stopCameraLoop();
        if (hideBannerRunnable != null) {
            mainHandler.removeCallbacks(hideBannerRunnable);
        }
        executor.shutdownNow();
    }

    private void startAutoPolling() {
        stopAutoPolling();
        mainHandler.postDelayed(autoPollRunnable, POLL_INTERVAL_MS);
    }

    private void stopAutoPolling() {
        mainHandler.removeCallbacks(autoPollRunnable);
    }

    private void startCameraLoop() {
        cameraLiveEnabled = true;
        updateCameraToggleUi();
        mainHandler.removeCallbacks(cameraLoopRunnable);
        if (!cameraFetchInFlight.get()) {
            fetchCameraFrame(true);
        }
    }

    private void stopCameraLoop() {
        cameraLiveEnabled = false;
        mainHandler.removeCallbacks(cameraLoopRunnable);
        updateCameraToggleUi();
    }

    private void updateCameraToggleUi() {
        if (cameraToggleBtn != null) {
            if (cameraLiveEnabled) {
                cameraToggleBtn.setText("Pause Live");
                cameraToggleBtn.setBackground(roundedBox("#B45309", "#F59E0B", dp(12)));
                cameraToggleBtn.setTextColor(Color.WHITE);
            } else {
                cameraToggleBtn.setText("Start Live");
                cameraToggleBtn.setBackground(roundedBox("#047857", "#10B981", dp(12)));
                cameraToggleBtn.setTextColor(Color.WHITE);
            }
        }
    }

    private LinearLayout buildTopHeader() {
        LinearLayout bar = new LinearLayout(this);
        bar.setOrientation(LinearLayout.HORIZONTAL);
        bar.setGravity(Gravity.CENTER_VERTICAL);
        bar.setPadding(dp(14), dp(12), dp(14), dp(12));
        bar.setBackgroundColor(Color.parseColor("#042F24"));

        ImageView badge = new ImageView(this);
        badge.setImageResource(R.drawable.ic_robotsys_logo);
        badge.setScaleType(ImageView.ScaleType.FIT_CENTER);
        badge.setContentDescription("RobotSys logo");
        LinearLayout.LayoutParams badgeLp = new LinearLayout.LayoutParams(dp(36), dp(36));
        badgeLp.rightMargin = dp(10);
        bar.addView(badge, badgeLp);

        LinearLayout titles = new LinearLayout(this);
        titles.setOrientation(LinearLayout.VERTICAL);

        TextView title = new TextView(this);
        title.setText("RobotSys Controller");
        title.setTextColor(Color.WHITE);
        title.setTextSize(TypedValue.COMPLEX_UNIT_SP, 15);
        title.setTypeface(Typeface.DEFAULT_BOLD);
        titles.addView(title);

        headerSubtitle = new TextView(this);
        headerSubtitle.setTextColor(Color.parseColor("#A7F3D0"));
        headerSubtitle.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        titles.addView(headerSubtitle);

        bar.addView(titles, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f));

        headerRotateBtn = createButton("Landscape", "#064E3B", "#D1FAE5", "#10B981", dp(16), 11);
        headerRotateBtn.setPadding(dp(12), 0, dp(12), 0);
        headerRotateBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            if (isLandscape()) {
                setRequestedOrientation(ActivityInfo.SCREEN_ORIENTATION_PORTRAIT);
            } else {
                setRequestedOrientation(ActivityInfo.SCREEN_ORIENTATION_SENSOR_LANDSCAPE);
            }
        });
        LinearLayout.LayoutParams rotLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, dp(32));
        rotLp.rightMargin = dp(8);
        bar.addView(headerRotateBtn, rotLp);

        headerSyncBtn = createButton("Sync", "#065F46", "#FFFFFF", "#10B981", dp(16), 11);
        headerSyncBtn.setPadding(dp(12), 0, dp(12), 0);
        headerSyncBtn.setOnClickListener(v -> {
            if (isAuthenticated()) {
                fetchStatus(true);
                if (activeTabIndex == 1) {
                    fetchCameraFrame(cameraLiveEnabled);
                }
            }
        });
        bar.addView(headerSyncBtn, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, dp(32)));

        return bar;
    }

    private View buildLoginScreen() {
        ScrollView scroll = new ScrollView(this);
        scroll.setFillViewport(true);
        scroll.setBackgroundColor(Color.parseColor("#F4F6F4"));

        LinearLayout container = new LinearLayout(this);
        container.setOrientation(LinearLayout.VERTICAL);
        container.setGravity(Gravity.CENTER_HORIZONTAL);
        container.setPadding(dp(20), dp(22), dp(20), dp(28));

        LinearLayout card = createLightCard();

        ImageView loginLogo = new ImageView(this);
        loginLogo.setImageResource(R.drawable.ic_robotsys_logo);
        loginLogo.setScaleType(ImageView.ScaleType.FIT_CENTER);
        loginLogo.setContentDescription("RobotSys logo");
        LinearLayout.LayoutParams logoLp = new LinearLayout.LayoutParams(dp(54), dp(54));
        logoLp.bottomMargin = dp(12);
        card.addView(loginLogo, logoLp);

        TextView eyebrow = new TextView(this);
        eyebrow.setText("SANCTUM SECURE SIGN-IN");
        eyebrow.setTextColor(Color.parseColor("#047857"));
        eyebrow.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        eyebrow.setTypeface(Typeface.DEFAULT_BOLD);
        card.addView(eyebrow);

        TextView heading = new TextView(this);
        heading.setText("Connect to RobotSys");
        heading.setTextColor(Color.parseColor("#18181B"));
        heading.setTextSize(TypedValue.COMPLEX_UNIT_SP, 21);
        heading.setTypeface(Typeface.DEFAULT_BOLD);
        card.addView(heading, topMarginLp(dp(4)));

        TextView sub = new TextView(this);
        sub.setText("Sign in with your administrator account to sync telemetry and launch the dual-hand controller & live robot camera.");
        sub.setTextColor(Color.parseColor("#52525B"));
        sub.setTextSize(TypedValue.COMPLEX_UNIT_SP, 13);
        card.addView(sub, topMarginLp(dp(6)));

        card.addView(createFieldLabel("Laravel Server URL"), topMarginLp(dp(16)));
        loginServerInput = createInput(
                prefs.getString(KEY_BASE_URL, ""),
                "https://your-app.up.railway.app or http://192.168.x.x:8000",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI
        );
        card.addView(loginServerInput, topMarginLp(dp(6)));

        TextView urlHint = new TextView(this);
        urlHint.setText("Use your deployed HTTPS domain, or your PC's Wi-Fi IP (e.g. http://192.168.x.x:8000).");
        urlHint.setTextColor(Color.parseColor("#71717A"));
        urlHint.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        card.addView(urlHint, topMarginLp(dp(4)));

        card.addView(createFieldLabel("Administrator Email"), topMarginLp(dp(12)));
        loginEmailInput = createInput(
                prefs.getString(KEY_LAST_EMAIL, ""),
                "admin@example.com",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS
        );
        card.addView(loginEmailInput, topMarginLp(dp(6)));

        emailErrorText = createErrorText();
        card.addView(emailErrorText, topMarginLp(dp(4)));

        LinearLayout passLabelRow = new LinearLayout(this);
        passLabelRow.setOrientation(LinearLayout.HORIZONTAL);
        passLabelRow.setGravity(Gravity.CENTER_VERTICAL);
        passLabelRow.addView(createFieldLabel("Password"),
                new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f));

        togglePasswordBtn = new Button(this);
        togglePasswordBtn.setText("Show");
        togglePasswordBtn.setAllCaps(false);
        togglePasswordBtn.setTextColor(Color.parseColor("#047857"));
        togglePasswordBtn.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        togglePasswordBtn.setTypeface(Typeface.DEFAULT_BOLD);
        togglePasswordBtn.setBackgroundColor(Color.TRANSPARENT);
        togglePasswordBtn.setPadding(dp(8), dp(2), dp(4), dp(2));
        togglePasswordBtn.setMinHeight(0);
        togglePasswordBtn.setMinimumHeight(0);
        togglePasswordBtn.setOnClickListener(v -> togglePasswordVisibility());
        passLabelRow.addView(togglePasswordBtn, new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT));
        card.addView(passLabelRow, topMarginLp(dp(12)));

        loginPasswordInput = createInput(
                "",
                "Enter your password",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD
        );
        card.addView(loginPasswordInput, topMarginLp(dp(6)));

        passwordErrorText = createErrorText();
        card.addView(passwordErrorText, topMarginLp(dp(4)));

        loginSubmitBtn = createButton("Sign In & Launch Controller", "#047857", "#FFFFFF", "#065F46", dp(14), 14);
        loginSubmitBtn.setOnClickListener(v -> performLogin());
        LinearLayout.LayoutParams btnLp = new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, dp(48));
        btnLp.topMargin = dp(18);
        card.addView(loginSubmitBtn, btnLp);

        container.addView(card, new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT));
        scroll.addView(container);
        return scroll;
    }

    private void togglePasswordVisibility() {
        passwordVisible = !passwordVisible;
        int selection = loginPasswordInput.getSelectionEnd();
        loginPasswordInput.setInputType(passwordVisible
                ? InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_VISIBLE_PASSWORD
                : InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_PASSWORD);
        loginPasswordInput.setTypeface(Typeface.DEFAULT);
        if (selection >= 0) {
            loginPasswordInput.setSelection(selection);
        }
        togglePasswordBtn.setText(passwordVisible ? "Hide" : "Show");
    }

    private LinearLayout buildAuthenticatedShell() {
        LinearLayout shell = new LinearLayout(this);
        shell.setOrientation(LinearLayout.VERTICAL);

        FrameLayout pages = new FrameLayout(this);
        tabControllerView = buildControllerTab();
        tabCameraView = buildCameraTab();
        tabSettingsView = buildSettingsTab();

        pages.addView(tabControllerView, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        pages.addView(tabCameraView, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        pages.addView(tabSettingsView, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));

        shell.addView(pages, new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, 0, 1f));

        View divider = new View(this);
        divider.setBackgroundColor(Color.parseColor("#1E332C"));
        shell.addView(divider, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(1)));

        bottomNavBar = new LinearLayout(this);
        bottomNavBar.setOrientation(LinearLayout.HORIZONTAL);
        bottomNavBar.setPadding(dp(12), dp(8), dp(12), dp(10));
        bottomNavBar.setBackgroundColor(Color.parseColor("#0B1412"));

        navControllerBtn = createNavTabButton("Controller Pad", () -> switchTab(0));
        navCameraBtn = createNavTabButton("Live Camera", () -> switchTab(1));
        navSettingsBtn = createNavTabButton("Settings", () -> switchTab(2));

        bottomNavBar.addView(navControllerBtn, new LinearLayout.LayoutParams(0, dp(40), 1f));
        LinearLayout.LayoutParams midLp = new LinearLayout.LayoutParams(0, dp(40), 1f);
        midLp.leftMargin = dp(8);
        midLp.rightMargin = dp(8);
        bottomNavBar.addView(navCameraBtn, midLp);
        bottomNavBar.addView(navSettingsBtn, new LinearLayout.LayoutParams(0, dp(40), 1f));

        shell.addView(bottomNavBar, new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT));

        switchTab(0);
        return shell;
    }

    private View buildControllerTab() {
        ScrollView scroll = new ScrollView(this);
        scroll.setFillViewport(true);
        scroll.setBackgroundColor(Color.parseColor("#0B1412"));

        controllerScrollContent = new LinearLayout(this);
        LinearLayout col = controllerScrollContent;
        col.setOrientation(LinearLayout.VERTICAL);
        col.setPadding(dp(12), dp(10), dp(12), dp(14));

        // 1. Synced Telemetry HUD Card (Pickup Success, Reference Load, Bin Levels & Reset Bins)
        hudCard = createDarkCard("#111E1B", "#1E3A32");
        hudCard.setPadding(dp(12), dp(10), dp(12), dp(10));

        LinearLayout hudTop = new LinearLayout(this);
        hudTop.setOrientation(LinearLayout.HORIZONTAL);
        hudTop.setGravity(Gravity.CENTER_VERTICAL);

        telemetryRobotText = new TextView(this);
        telemetryRobotText.setText(getRobotId());
        telemetryRobotText.setTextColor(Color.WHITE);
        telemetryRobotText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 14);
        telemetryRobotText.setTypeface(Typeface.DEFAULT_BOLD);
        hudTop.addView(telemetryRobotText, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f));

        directStatusText = new TextView(this);
        directStatusText.setText("ESP32 Ready");
        directStatusText.setTextColor(Color.parseColor("#6EE7B7"));
        directStatusText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        directStatusText.setPadding(0, 0, dp(8), 0);
        hudTop.addView(directStatusText);

        telemetryStatusPill = new TextView(this);
        telemetryStatusPill.setText("Awaiting Data");
        telemetryStatusPill.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        telemetryStatusPill.setTypeface(Typeface.DEFAULT_BOLD);
        telemetryStatusPill.setPadding(dp(9), dp(3), dp(9), dp(3));
        styleStatusPill(telemetryStatusPill, "neutral");
        hudTop.addView(telemetryStatusPill);

        Button quickEmptyBtn = createButton("Empty Bins", "#1F2937", "#FDE68A", "#92400E", dp(12), 10);
        quickEmptyBtn.setPadding(dp(8), 0, dp(8), 0);
        quickEmptyBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            confirmAndResetBins();
        });
        LinearLayout.LayoutParams emptyLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, dp(26));
        emptyLp.leftMargin = dp(8);
        hudTop.addView(quickEmptyBtn, emptyLp);

        hudCard.addView(hudTop);

        hudMetricsRow = new LinearLayout(this);
        LinearLayout hudMetrics = hudMetricsRow;
        hudMetrics.setOrientation(LinearLayout.HORIZONTAL);
        hudMetrics.setGravity(Gravity.CENTER_VERTICAL);

        // Pickup Success Rate compact block
        LinearLayout successWrap = new LinearLayout(this);
        successWrap.setOrientation(LinearLayout.VERTICAL);
        LinearLayout successLabelRow = new LinearLayout(this);
        successLabelRow.setOrientation(LinearLayout.HORIZONTAL);
        TextView successTitle = new TextView(this);
        successTitle.setText("SUCCESS ");
        successTitle.setTextColor(Color.parseColor("#9CA3AF"));
        successTitle.setTextSize(TypedValue.COMPLEX_UNIT_SP, 10);
        successTitle.setTypeface(Typeface.DEFAULT_BOLD);
        successLabelRow.addView(successTitle);

        telemetrySuccessText = new TextView(this);
        telemetrySuccessText.setText("--%");
        telemetrySuccessText.setTextColor(Color.WHITE);
        telemetrySuccessText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        telemetrySuccessText.setTypeface(Typeface.DEFAULT_BOLD);
        successLabelRow.addView(telemetrySuccessText);
        successWrap.addView(successLabelRow);

        FrameLayout successTrack = new FrameLayout(this);
        successTrack.setBackground(roundedBox("#1F2937", "#374151", dp(99)));
        successBarFill = new View(this);
        successBarFill.setBackground(roundedBox("#10B981", "#10B981", dp(99)));
        successTrack.addView(successBarFill, new FrameLayout.LayoutParams(0, ViewGroup.LayoutParams.MATCH_PARENT));
        LinearLayout.LayoutParams trackLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(6));
        trackLp.topMargin = dp(4);
        successWrap.addView(successTrack, trackLp);

        LinearLayout.LayoutParams successWrapLp = new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1.15f);
        successWrapLp.rightMargin = dp(6);
        hudMetrics.addView(successWrap, successWrapLp);

        telemetryLoadChip = createDarkMetricChip("Load: 0/20 (0%)");
        LinearLayout.LayoutParams lChipLp = new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1.05f);
        lChipLp.rightMargin = dp(6);
        hudMetrics.addView(telemetryLoadChip, lChipLp);

        telemetryPlasticBinText = createDarkMetricChip("Plastic: --");
        LinearLayout.LayoutParams pChipLp = new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 0.9f);
        pChipLp.rightMargin = dp(6);
        hudMetrics.addView(telemetryPlasticBinText, pChipLp);

        telemetryGeneralBinText = createDarkMetricChip("General: --");
        hudMetrics.addView(telemetryGeneralBinText, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 0.9f));

        hudCard.addView(hudMetrics, topMarginLp(dp(8)));

        telemetryUpdatedText = new TextView(this);
        telemetryUpdatedText.setText("Telemetry: checking...");
        telemetryUpdatedText.setTextColor(Color.parseColor("#9CA3AF"));
        telemetryUpdatedText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 10);
        hudCard.addView(telemetryUpdatedText, topMarginLp(dp(5)));

        col.addView(hudCard);

        // 2. Dual-Hand Controller Decks Container (Horizontal in Landscape, Vertical in Portrait)
        controllerDecksContainer = new LinearLayout(this);
        controllerDecksContainer.setOrientation(isLandscape() ? LinearLayout.HORIZONTAL : LinearLayout.VERTICAL);

        wheelDeckCard = buildWheelMovementDeck();
        armDeckCard = buildRoboticArmDeck();

        controllerDecksContainer.addView(wheelDeckCard);
        controllerDecksContainer.addView(armDeckCard);

        col.addView(controllerDecksContainer, topMarginLp(dp(10)));
        scroll.addView(col);
        return scroll;
    }

    private View buildCameraTab() {
        ScrollView scroll = new ScrollView(this);
        scroll.setFillViewport(true);
        scroll.setBackgroundColor(Color.parseColor("#0B1412"));

        LinearLayout col = new LinearLayout(this);
        col.setOrientation(LinearLayout.VERTICAL);
        col.setPadding(dp(12), dp(10), dp(12), dp(16));

        cameraSplitContainer = new LinearLayout(this);
        cameraSplitContainer.setOrientation(isLandscape() ? LinearLayout.HORIZONTAL : LinearLayout.VERTICAL);

        // Left / Top: Live Camera Feed Viewport Card
        cameraViewportCard = createDarkCard("#111E1B", "#1E3A32");
        LinearLayout camHeader = new LinearLayout(this);
        camHeader.setOrientation(LinearLayout.HORIZONTAL);
        camHeader.setGravity(Gravity.CENTER_VERTICAL);

        TextView camTitle = new TextView(this);
        camTitle.setText("LIVE ROBOT CAMERA");
        camTitle.setTextColor(Color.parseColor("#A7F3D0"));
        camTitle.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        camTitle.setTypeface(Typeface.DEFAULT_BOLD);
        camHeader.addView(camTitle, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f));

        cameraLivePill = new TextView(this);
        cameraLivePill.setText("Standby");
        cameraLivePill.setTextSize(TypedValue.COMPLEX_UNIT_SP, 10);
        cameraLivePill.setTypeface(Typeface.DEFAULT_BOLD);
        cameraLivePill.setPadding(dp(9), dp(3), dp(9), dp(3));
        styleStatusPill(cameraLivePill, "neutral");
        camHeader.addView(cameraLivePill);
        cameraViewportCard.addView(camHeader);

        cameraFrameContainer = new FrameLayout(this);
        cameraFrameContainer.setBackground(roundedBox("#050A09", "#1F352E", dp(12)));
        LinearLayout.LayoutParams frameLp = new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, dp(isLandscape() ? 210 : 250));
        frameLp.topMargin = dp(8);

        cameraPreviewImage = new ImageView(this);
        cameraPreviewImage.setScaleType(ImageView.ScaleType.FIT_CENTER);
        cameraFrameContainer.addView(cameraPreviewImage, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));

        cameraPlaceholderText = new TextView(this);
        cameraPlaceholderText.setText("Connecting to ESP32-CAM (" + getCameraBaseUrl() + ")...\nTap Start Live or Capture Frame.");
        cameraPlaceholderText.setTextColor(Color.parseColor("#9CA3AF"));
        cameraPlaceholderText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        cameraPlaceholderText.setGravity(Gravity.CENTER);
        cameraPlaceholderText.setPadding(dp(16), dp(16), dp(16), dp(16));
        cameraFrameContainer.addView(cameraPlaceholderText, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));

        cameraViewportCard.addView(cameraFrameContainer, frameLp);

        cameraMetaText = new TextView(this);
        cameraMetaText.setText("Source: " + buildCameraCaptureUrl(getCameraBaseUrl()));
        cameraMetaText.setTextColor(Color.parseColor("#9CA3AF"));
        cameraMetaText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        cameraViewportCard.addView(cameraMetaText, topMarginLp(dp(6)));

        // Right / Bottom: Live Stream Controls & Quick Robot Actions
        cameraControlCard = createDarkCard("#111E1B", "#1E3A32");
        TextView ctrlTitle = new TextView(this);
        ctrlTitle.setText("CAMERA & QUICK SORT");
        ctrlTitle.setTextColor(Color.parseColor("#A7F3D0"));
        ctrlTitle.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        ctrlTitle.setTypeface(Typeface.DEFAULT_BOLD);
        cameraControlCard.addView(ctrlTitle);

        TextView ctrlSub = new TextView(this);
        ctrlSub.setText("Streams live JPEG frames directly from ESP32-CAM or via your hosted Laravel snapshot proxy.");
        ctrlSub.setTextColor(Color.parseColor("#9CA3AF"));
        ctrlSub.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        cameraControlCard.addView(ctrlSub, topMarginLp(dp(3)));

        LinearLayout.LayoutParams halfL = new LinearLayout.LayoutParams(0, dp(46), 1f);
        halfL.rightMargin = dp(5);
        LinearLayout.LayoutParams halfR = new LinearLayout.LayoutParams(0, dp(46), 1f);
        halfR.leftMargin = dp(5);

        LinearLayout camBtnRow1 = new LinearLayout(this);
        camBtnRow1.setOrientation(LinearLayout.HORIZONTAL);
        cameraToggleBtn = createGamepadActionButton("Start Live", "#047857", "#FFFFFF", "#10B981");
        cameraToggleBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            if (cameraLiveEnabled) {
                stopCameraLoop();
                cameraLivePill.setText("Paused");
                styleStatusPill(cameraLivePill, "neutral");
            } else {
                startCameraLoop();
            }
        });
        cameraSnapBtn = createGamepadActionButton("Capture Frame", "#182B26", "#FFFFFF", "#2D5247");
        cameraSnapBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            fetchCameraFrame(false);
        });
        camBtnRow1.addView(cameraToggleBtn, halfL);
        camBtnRow1.addView(cameraSnapBtn, halfR);
        cameraControlCard.addView(camBtnRow1, topMarginLp(dp(10)));

        LinearLayout camBtnRow2 = new LinearLayout(this);
        camBtnRow2.setOrientation(LinearLayout.HORIZONTAL);
        Button grabPlasticBtn = createGamepadActionButton("GRAB → PLASTIC\nBin (P)", "#064E3B", "#D1FAE5", "#10B981");
        grabPlasticBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("P");
        });
        Button grabGeneralBtn = createGamepadActionButton("GRAB → GENERAL\nBin (G)", "#1E293B", "#E2E8F0", "#475569");
        grabGeneralBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("G");
        });
        camBtnRow2.addView(grabPlasticBtn, halfL);
        camBtnRow2.addView(grabGeneralBtn, halfR);
        cameraControlCard.addView(camBtnRow2, topMarginLp(dp(8)));

        LinearLayout camBtnRow3 = new LinearLayout(this);
        camBtnRow3.setOrientation(LinearLayout.HORIZONTAL);
        Button homeBtn = createGamepadActionButton("HOME ARM (H)", "#0F1D19", "#E5E7EB", "#2D5247");
        homeBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("H");
        });
        Button stopBtn = createGamepadActionButton("■ STOP (S)", "#B91C1C", "#FFFFFF", "#EF4444");
        stopBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            setDriveMode(false);
            sendDirectCommand("S");
            sendApiCommand("STOP", true);
        });
        camBtnRow3.addView(homeBtn, halfL);
        camBtnRow3.addView(stopBtn, halfR);
        cameraControlCard.addView(camBtnRow3, topMarginLp(dp(8)));

        cameraActionStatusText = new TextView(this);
        cameraActionStatusText.setText("Direct command status: Ready");
        cameraActionStatusText.setTextColor(Color.parseColor("#6EE7B7"));
        cameraActionStatusText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        cameraControlCard.addView(cameraActionStatusText, topMarginLp(dp(10)));

        cameraSplitContainer.addView(cameraViewportCard);
        cameraSplitContainer.addView(cameraControlCard);
        col.addView(cameraSplitContainer);

        scroll.addView(col);
        return scroll;
    }

    private LinearLayout buildWheelMovementDeck() {
        LinearLayout card = createDarkCard("#111E1B", "#1E3A32");

        LinearLayout head = new LinearLayout(this);
        head.setOrientation(LinearLayout.HORIZONTAL);
        head.setGravity(Gravity.CENTER_VERTICAL);

        TextView title = new TextView(this);
        title.setText("WHEELS & DRIVE MODE");
        title.setTextColor(Color.parseColor("#A7F3D0"));
        title.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        title.setTypeface(Typeface.DEFAULT_BOLD);
        head.addView(title, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f));

        TextView hint = new TextView(this);
        hint.setText("Hold to drive");
        hint.setTextColor(Color.parseColor("#9CA3AF"));
        hint.setTextSize(TypedValue.COMPLEX_UNIT_SP, 10);
        head.addView(hint);
        card.addView(head);

        // Segmented AUTO / MANUAL Mode Switch
        modeTrackView = new LinearLayout(this);
        LinearLayout modeTrack = modeTrackView;
        modeTrack.setOrientation(LinearLayout.HORIZONTAL);
        modeTrack.setPadding(dp(4), dp(4), dp(4), dp(4));
        modeTrack.setBackground(roundedBox("#09110F", "#1F352E", dp(14)));

        modeAutoBtn = createButton("AUTO MODE", "#111E1B", "#9CA3AF", "#1F352E", dp(10), 12);
        modeManualBtn = createButton("MANUAL MODE", "#047857", "#FFFFFF", "#10B981", dp(10), 12);

        modeAutoBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            setDriveMode(true);
            sendDirectCommand("A");
            sendApiCommand("START", true);
        });
        modeManualBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            setDriveMode(false);
            sendDirectCommand("M");
            sendApiCommand("RESET", true);
        });

        LinearLayout.LayoutParams halfL = new LinearLayout.LayoutParams(0, dp(40), 1f);
        halfL.rightMargin = dp(3);
        LinearLayout.LayoutParams halfR = new LinearLayout.LayoutParams(0, dp(40), 1f);
        halfR.leftMargin = dp(3);
        modeTrack.addView(modeAutoBtn, halfL);
        modeTrack.addView(modeManualBtn, halfR);
        card.addView(modeTrack, topMarginLp(dp(10)));

        // Recessed Gamepad D-Pad
        dpadContainerBox = new LinearLayout(this);
        LinearLayout padBox = dpadContainerBox;
        padBox.setOrientation(LinearLayout.VERTICAL);
        padBox.setPadding(dp(10), dp(10), dp(10), dp(10));
        padBox.setBackground(roundedBox("#09110F", "#1F352E", dp(18)));

        padBox.addView(buildDpadRow(null, "▲ FWD", "F", false, null));
        dpadRowMid = buildDpadRow("◀ LEFT", "■ STOP", "S", true, "▶ RIGHT");
        padBox.addView(dpadRowMid, topMarginLp(dp(8)));
        dpadRowBottom = buildDpadRow(null, "▼ BACK", "B", false, null);
        padBox.addView(dpadRowBottom, topMarginLp(dp(8)));
        card.addView(padBox, topMarginLp(dp(10)));

        setDriveMode(false);
        return card;
    }

    private void setDriveMode(boolean auto) {
        isAutoMode = auto;
        if (modeAutoBtn != null && modeManualBtn != null) {
            if (auto) {
                modeAutoBtn.setBackground(roundedBox("#047857", "#10B981", dp(10)));
                modeAutoBtn.setTextColor(Color.WHITE);
                modeManualBtn.setBackground(roundedBox("#0B1412", "#1F352E", dp(10)));
                modeManualBtn.setTextColor(Color.parseColor("#9CA3AF"));
            } else {
                modeManualBtn.setBackground(roundedBox("#047857", "#10B981", dp(10)));
                modeManualBtn.setTextColor(Color.WHITE);
                modeAutoBtn.setBackground(roundedBox("#0B1412", "#1F352E", dp(10)));
                modeAutoBtn.setTextColor(Color.parseColor("#9CA3AF"));
            }
        }
    }

    private LinearLayout buildRoboticArmDeck() {
        LinearLayout card = createDarkCard("#111E1B", "#1E3A32");

        LinearLayout head = new LinearLayout(this);
        head.setOrientation(LinearLayout.HORIZONTAL);
        head.setGravity(Gravity.CENTER_VERTICAL);

        TextView title = new TextView(this);
        title.setText("6-DOF ROBOTIC ARM");
        title.setTextColor(Color.parseColor("#A7F3D0"));
        title.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        title.setTypeface(Typeface.DEFAULT_BOLD);
        head.addView(title, new LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f));

        TextView hint = new TextView(this);
        hint.setText("Gripper & Poses");
        hint.setTextColor(Color.parseColor("#9CA3AF"));
        hint.setTextSize(TypedValue.COMPLEX_UNIT_SP, 10);
        head.addView(hint);
        card.addView(head);

        LinearLayout.LayoutParams halfL = new LinearLayout.LayoutParams(0, dp(48), 1f);
        halfL.rightMargin = dp(5);
        LinearLayout.LayoutParams halfR = new LinearLayout.LayoutParams(0, dp(48), 1f);
        halfR.leftMargin = dp(5);

        // 1. Gripper Open / Close
        LinearLayout gripRow = new LinearLayout(this);
        gripRow.setOrientation(LinearLayout.HORIZONTAL);
        Button openBtn = createGamepadActionButton("OPEN GRIP\n(Ch 5)", "#182B26", "#FFFFFF", "#2D5247");
        openBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("O");
        });
        Button closeBtn = createGamepadActionButton("CLOSE GRIP\n(Ch 5)", "#182B26", "#FFFFFF", "#2D5247");
        closeBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("C");
        });
        armActionButtons.add(openBtn);
        armActionButtons.add(closeBtn);
        gripRow.addView(openBtn, halfL);
        gripRow.addView(closeBtn, halfR);
        armRows.add(gripRow);
        card.addView(gripRow, topMarginLp(dp(10)));

        // 2. Smart Grab -> Bin Sorting
        LinearLayout sortRow = new LinearLayout(this);
        sortRow.setOrientation(LinearLayout.HORIZONTAL);
        Button plasticBtn = createGamepadActionButton("GRAB → PLASTIC\nBin (P)", "#064E3B", "#D1FAE5", "#10B981");
        plasticBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("P");
        });
        Button generalBtn = createGamepadActionButton("GRAB → GENERAL\nBin (G)", "#1E293B", "#E2E8F0", "#475569");
        generalBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("G");
        });
        LinearLayout.LayoutParams halfL2 = new LinearLayout.LayoutParams(0, dp(48), 1f);
        halfL2.rightMargin = dp(5);
        LinearLayout.LayoutParams halfR2 = new LinearLayout.LayoutParams(0, dp(48), 1f);
        halfR2.leftMargin = dp(5);
        armActionButtons.add(plasticBtn);
        armActionButtons.add(generalBtn);
        sortRow.addView(plasticBtn, halfL2);
        sortRow.addView(generalBtn, halfR2);
        armRows.add(sortRow);
        card.addView(sortRow, topMarginLp(dp(8)));

        // 3. Quick Arm Reach Poses
        LinearLayout poseRow = new LinearLayout(this);
        poseRow.setOrientation(LinearLayout.HORIZONTAL);
        Button frontPoseBtn = createGamepadActionButton("FRONT REACH", "#182B26", "#A7F3D0", "#2D5247");
        frontPoseBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectPath("/arm/preview?pose=front", "Front Reach");
        });
        Button rearPoseBtn = createGamepadActionButton("REAR DROP", "#182B26", "#A7F3D0", "#2D5247");
        rearPoseBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectPath("/arm/preview?pose=rear", "Rear Drop");
        });
        LinearLayout.LayoutParams poseL = new LinearLayout.LayoutParams(0, dp(44), 1f);
        poseL.rightMargin = dp(5);
        LinearLayout.LayoutParams poseR = new LinearLayout.LayoutParams(0, dp(44), 1f);
        poseR.leftMargin = dp(5);
        armActionButtons.add(frontPoseBtn);
        armActionButtons.add(rearPoseBtn);
        poseRow.addView(frontPoseBtn, poseL);
        poseRow.addView(rearPoseBtn, poseR);
        armRows.add(poseRow);
        card.addView(poseRow, topMarginLp(dp(8)));

        // 4. Base Swivel & Home Row
        LinearLayout baseRow = new LinearLayout(this);
        baseRow.setOrientation(LinearLayout.HORIZONTAL);
        Button baseLeftBtn = createGamepadActionButton("⟲ BASE\n+5°", "#0F1D19", "#E5E7EB", "#2D5247");
        baseLeftBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("[");
        });
        Button homeArmBtn = createGamepadActionButton("HOME\nARM (H)", "#047857", "#FFFFFF", "#10B981");
        homeArmBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("H");
        });
        Button baseRightBtn = createGamepadActionButton("BASE ⟳\n-5°", "#0F1D19", "#E5E7EB", "#2D5247");
        baseRightBtn.setOnClickListener(v -> {
            v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
            sendDirectCommand("]");
        });

        LinearLayout.LayoutParams t1 = new LinearLayout.LayoutParams(0, dp(48), 1f);
        LinearLayout.LayoutParams t2 = new LinearLayout.LayoutParams(0, dp(48), 1f);
        t2.leftMargin = dp(6);
        t2.rightMargin = dp(6);
        LinearLayout.LayoutParams t3 = new LinearLayout.LayoutParams(0, dp(48), 1f);
        armActionButtons.add(baseLeftBtn);
        armActionButtons.add(homeArmBtn);
        armActionButtons.add(baseRightBtn);
        baseRow.addView(baseLeftBtn, t1);
        baseRow.addView(homeArmBtn, t2);
        baseRow.addView(baseRightBtn, t3);
        armRows.add(baseRow);
        card.addView(baseRow, topMarginLp(dp(8)));

        return card;
    }

    private LinearLayout buildDpadRow(String leftLabel, String centerLabel, String centerCmd, boolean centerDanger, String rightLabel) {
        LinearLayout row = new LinearLayout(this);
        row.setOrientation(LinearLayout.HORIZONTAL);

        LinearLayout.LayoutParams c1 = new LinearLayout.LayoutParams(0, dp(56), 1f);
        LinearLayout.LayoutParams c2 = new LinearLayout.LayoutParams(0, dp(56), 1f);
        c2.leftMargin = dp(8);
        c2.rightMargin = dp(8);
        LinearLayout.LayoutParams c3 = new LinearLayout.LayoutParams(0, dp(56), 1f);

        if (leftLabel != null) {
            Button leftBtn = createHoldDriveButton(leftLabel, "L");
            dpadButtons.add(leftBtn);
            row.addView(leftBtn, c1);
        } else {
            row.addView(new View(this), c1);
        }

        if (centerDanger) {
            Button midBtn = createButton(centerLabel, "#B91C1C", "#FFFFFF", "#EF4444", dp(14), 11);
            midBtn.setOnClickListener(v -> {
                v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
                setDriveMode(false);
                sendDirectCommand("S");
                sendApiCommand("STOP", true);
            });
            dpadButtons.add(midBtn);
            row.addView(midBtn, c2);
        } else {
            Button midBtn = createHoldDriveButton(centerLabel, centerCmd);
            dpadButtons.add(midBtn);
            row.addView(midBtn, c2);
        }

        if (rightLabel != null) {
            Button rightBtn = createHoldDriveButton(rightLabel, "R");
            dpadButtons.add(rightBtn);
            row.addView(rightBtn, c3);
        } else {
            row.addView(new View(this), c3);
        }

        return row;
    }

    private Button createHoldDriveButton(String label, String cmd) {
        Button btn = createButton(label, "#182B26", "#FFFFFF", "#2D5247", dp(14), 11);
        btn.setOnTouchListener((v, event) -> {
            int action = event.getActionMasked();
            if (action == MotionEvent.ACTION_DOWN) {
                v.getParent().requestDisallowInterceptTouchEvent(true);
                v.performHapticFeedback(HapticFeedbackConstants.KEYBOARD_TAP);
                v.setBackground(roundedBox("#047857", "#34D399", dp(14)));
                btn.setTextColor(Color.WHITE);
                if (isAutoMode) {
                    setDriveMode(false);
                }
                sendDirectCommand(cmd);
                return true;
            } else if (action == MotionEvent.ACTION_UP || action == MotionEvent.ACTION_CANCEL) {
                v.getParent().requestDisallowInterceptTouchEvent(false);
                v.setBackground(roundedBox("#182B26", "#2D5247", dp(14)));
                btn.setTextColor(Color.WHITE);
                sendDirectCommand("S");
                return true;
            }
            return false;
        });
        return btn;
    }

    private Button createGamepadActionButton(String label, String fillHex, String textHex, String strokeHex) {
        Button btn = createButton(label, fillHex, textHex, strokeHex, dp(12), 11);
        btn.setPadding(dp(6), dp(4), dp(6), dp(4));
        btn.setOnTouchListener((v, event) -> {
            int action = event.getActionMasked();
            if (action == MotionEvent.ACTION_DOWN) {
                v.setAlpha(0.72f);
            } else if (action == MotionEvent.ACTION_UP || action == MotionEvent.ACTION_CANCEL) {
                v.setAlpha(1.0f);
            }
            return false;
        });
        return btn;
    }

    private View buildSettingsTab() {
        ScrollView scroll = new ScrollView(this);
        scroll.setBackgroundColor(Color.parseColor("#F4F6F4"));
        LinearLayout col = new LinearLayout(this);
        col.setOrientation(LinearLayout.VERTICAL);
        col.setPadding(dp(14), dp(14), dp(14), dp(22));

        LinearLayout accountCard = createLightCard();
        TextView aTitle = new TextView(this);
        aTitle.setText("AUTHENTICATED ADMINISTRATOR");
        aTitle.setTextColor(Color.parseColor("#71717A"));
        aTitle.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        aTitle.setTypeface(Typeface.DEFAULT_BOLD);
        accountCard.addView(aTitle);

        accountNameText = new TextView(this);
        accountNameText.setTextColor(Color.parseColor("#18181B"));
        accountNameText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 16);
        accountNameText.setTypeface(Typeface.DEFAULT_BOLD);
        accountCard.addView(accountNameText, topMarginLp(dp(4)));

        accountEmailText = new TextView(this);
        accountEmailText.setTextColor(Color.parseColor("#52525B"));
        accountEmailText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 13);
        accountCard.addView(accountEmailText, topMarginLp(dp(2)));

        Button logoutBtn = createButton("Sign Out (Revoke Token)", "#FEF2F2", "#B91C1C", "#FECACA", dp(12), 13);
        logoutBtn.setOnClickListener(v -> performLogout());
        LinearLayout.LayoutParams outLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(44));
        outLp.topMargin = dp(14);
        accountCard.addView(logoutBtn, outLp);
        col.addView(accountCard);

        LinearLayout binsCard = createLightCard();
        TextView bTitle = new TextView(this);
        bTitle.setText("Robot Bin Management");
        bTitle.setTextColor(Color.parseColor("#18181B"));
        bTitle.setTextSize(TypedValue.COMPLEX_UNIT_SP, 15);
        bTitle.setTypeface(Typeface.DEFAULT_BOLD);
        binsCard.addView(bTitle);

        TextView bDesc = new TextView(this);
        bDesc.setText("Reset plastic waste, general waste, and reference load counters back to 0% after physically emptying the robot bins.");
        bDesc.setTextColor(Color.parseColor("#52525B"));
        bDesc.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        binsCard.addView(bDesc, topMarginLp(dp(4)));

        Button resetBinsBtn = createButton("Empty / Reset Bins (0%)", "#FFFBEB", "#92400E", "#FDE68A", dp(12), 13);
        resetBinsBtn.setOnClickListener(v -> confirmAndResetBins());
        LinearLayout.LayoutParams resetLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(44));
        resetLp.topMargin = dp(12);
        binsCard.addView(resetBinsBtn, resetLp);
        col.addView(binsCard, topMarginLp(dp(12)));

        LinearLayout connCard = createLightCard();
        TextView cTitle = new TextView(this);
        cTitle.setText("Connection Endpoints");
        cTitle.setTextColor(Color.parseColor("#18181B"));
        cTitle.setTextSize(TypedValue.COMPLEX_UNIT_SP, 15);
        cTitle.setTypeface(Typeface.DEFAULT_BOLD);
        connCard.addView(cTitle);

        connCard.addView(createFieldLabel("Active Robot ID"), topMarginLp(dp(12)));
        settingsRobotIdInput = createInput(getRobotId(), "ROBOT-001", InputType.TYPE_CLASS_TEXT);
        connCard.addView(settingsRobotIdInput, topMarginLp(dp(6)));

        connCard.addView(createFieldLabel("Laravel Sanctum API Base URL"), topMarginLp(dp(12)));
        settingsApiUrlInput = createInput(getBaseUrl(), "https://your-app.up.railway.app",
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI);
        connCard.addView(settingsApiUrlInput, topMarginLp(dp(6)));

        connCard.addView(createFieldLabel("Direct ESP32 Robot Controller URL"), topMarginLp(dp(12)));
        settingsDirectUrlInput = createInput(getDirectUrl(), DEFAULT_DIRECT_URL,
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI);
        connCard.addView(settingsDirectUrlInput, topMarginLp(dp(6)));

        connCard.addView(createFieldLabel("Direct ESP32-CAM URL"), topMarginLp(dp(12)));
        settingsCameraUrlInput = createInput(getCameraBaseUrl(), DEFAULT_CAMERA_URL,
                InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_VARIATION_URI);
        connCard.addView(settingsCameraUrlInput, topMarginLp(dp(6)));

        Button saveBtn = createButton("Save Connection Settings", "#047857", "#FFFFFF", "#065F46", dp(12), 13);
        saveBtn.setOnClickListener(v -> {
            String normalizedApi = normalizeUrl(settingsApiUrlInput.getText().toString(), false);
            String normalizedDirect = normalizeUrl(settingsDirectUrlInput.getText().toString(), true);
            String normalizedCam = normalizeUrl(settingsCameraUrlInput.getText().toString(), true);
            if (normalizedCam.isEmpty()) {
                normalizedCam = DEFAULT_CAMERA_URL;
            }
            String robotId = settingsRobotIdInput.getText().toString().trim();
            if (robotId.isEmpty()) {
                robotId = "ROBOT-001";
            }
            prefs.edit()
                    .putString(KEY_ROBOT_ID, robotId)
                    .putString(KEY_BASE_URL, normalizedApi)
                    .putString(KEY_DIRECT_URL, normalizedDirect)
                    .putString(KEY_CAMERA_URL, normalizedCam)
                    .apply();
            settingsRobotIdInput.setText(robotId);
            settingsApiUrlInput.setText(normalizedApi);
            settingsDirectUrlInput.setText(normalizedDirect);
            settingsCameraUrlInput.setText(normalizedCam);
            telemetryRobotText.setText(getRobotId());
            updateHeaderSubtitle();
            showBanner("Connection settings saved.", false);
            fetchStatus(true);
        });
        LinearLayout.LayoutParams saveLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(46));
        saveLp.topMargin = dp(16);
        connCard.addView(saveBtn, saveLp);

        Button testDirectBtn = createButton("Test Direct ESP32 Connection", "#FFFFFF", "#065F46", "#A7F3D0", dp(12), 13);
        testDirectBtn.setOnClickListener(v -> testDirectConnection());
        LinearLayout.LayoutParams testLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(42));
        testLp.topMargin = dp(8);
        connCard.addView(testDirectBtn, testLp);

        directTestResultText = new TextView(this);
        directTestResultText.setTextColor(Color.parseColor("#71717A"));
        directTestResultText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        directTestResultText.setVisibility(View.GONE);
        connCard.addView(directTestResultText, topMarginLp(dp(6)));

        Button testCameraBtn = createButton("Test ESP32-CAM Capture", "#FFFFFF", "#065F46", "#A7F3D0", dp(12), 13);
        testCameraBtn.setOnClickListener(v -> testCameraConnection());
        LinearLayout.LayoutParams testCamLp = new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(42));
        testCamLp.topMargin = dp(8);
        connCard.addView(testCameraBtn, testCamLp);

        cameraTestResultText = new TextView(this);
        cameraTestResultText.setTextColor(Color.parseColor("#71717A"));
        cameraTestResultText.setTextSize(TypedValue.COMPLEX_UNIT_SP, 11);
        cameraTestResultText.setVisibility(View.GONE);
        connCard.addView(cameraTestResultText, topMarginLp(dp(6)));

        col.addView(connCard, topMarginLp(dp(12)));
        scroll.addView(col);
        return scroll;
    }

    private void testDirectConnection() {
        String target = normalizeUrl(settingsDirectUrlInput.getText().toString(), true);
        directTestResultText.setVisibility(View.VISIBLE);
        directTestResultText.setTextColor(Color.parseColor("#52525B"));
        directTestResultText.setText("Pinging " + target + "...");
        executor.execute(() -> {
            HttpURLConnection conn = null;
            try {
                URL url = new URL(target + "/arm/config");
                conn = (HttpURLConnection) url.openConnection();
                conn.setRequestMethod("GET");
                conn.setConnectTimeout(2500);
                conn.setReadTimeout(2500);
                int code = conn.getResponseCode();
                runOnUiThread(() -> {
                    boolean ok = code >= 200 && code < 400;
                    directTestResultText.setTextColor(Color.parseColor(ok ? "#065F46" : "#92400E"));
                    directTestResultText.setText(ok
                            ? "ESP32 reachable at " + target + " (HTTP " + code + ")."
                            : "ESP32 responded with HTTP " + code + " at " + target + ".");
                });
            } catch (Exception e) {
                runOnUiThread(() -> {
                    directTestResultText.setTextColor(Color.parseColor("#991B1B"));
                    directTestResultText.setText("Cannot reach " + target + ". Make sure your phone is connected to the robot's Wi-Fi AP.");
                });
            } finally {
                if (conn != null) {
                    conn.disconnect();
                }
            }
        });
    }

    private void testCameraConnection() {
        String raw = normalizeUrl(settingsCameraUrlInput.getText().toString(), true);
        String target = buildCameraCaptureUrl(raw.isEmpty() ? DEFAULT_CAMERA_URL : raw);
        cameraTestResultText.setVisibility(View.VISIBLE);
        cameraTestResultText.setTextColor(Color.parseColor("#52525B"));
        cameraTestResultText.setText("Capturing test frame from " + target + "...");
        executor.execute(() -> {
            try {
                byte[] bytes = fetchImageBytes(target, null);
                Bitmap bmp = bytes != null ? BitmapFactory.decodeByteArray(bytes, 0, bytes.length) : null;
                runOnUiThread(() -> {
                    if (bmp != null) {
                        cameraTestResultText.setTextColor(Color.parseColor("#065F46"));
                        cameraTestResultText.setText(String.format(Locale.US,
                                "ESP32-CAM reachable (%dx%d, %.1f KB).",
                                bmp.getWidth(), bmp.getHeight(), bytes.length / 1024f));
                    } else {
                        cameraTestResultText.setTextColor(Color.parseColor("#92400E"));
                        cameraTestResultText.setText("ESP32-CAM responded, but did not return a valid image.");
                    }
                });
            } catch (Exception e) {
                runOnUiThread(() -> {
                    cameraTestResultText.setTextColor(Color.parseColor("#991B1B"));
                    cameraTestResultText.setText("Cannot reach " + target + ". Ensure your phone is on TrashCollector_Robot or TrashCollector_CAM.");
                });
            }
        });
    }

    private void switchTab(int index) {
        activeTabIndex = index;
        tabControllerView.setVisibility(index == 0 ? View.VISIBLE : View.GONE);
        tabCameraView.setVisibility(index == 1 ? View.VISIBLE : View.GONE);
        tabSettingsView.setVisibility(index == 2 ? View.VISIBLE : View.GONE);

        styleNavButton(navControllerBtn, index == 0);
        styleNavButton(navCameraBtn, index == 1);
        styleNavButton(navSettingsBtn, index == 2);

        if (index == 1) {
            if (isAuthenticated()) {
                startCameraLoop();
            }
        } else {
            stopCameraLoop();
        }
    }

    private Button createNavTabButton(String label, Runnable onClick) {
        Button b = new Button(this);
        b.setText(label);
        b.setAllCaps(false);
        b.setGravity(Gravity.CENTER);
        b.setMinHeight(0);
        b.setMinimumHeight(0);
        b.setPadding(dp(6), dp(2), dp(6), dp(2));
        b.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        b.setOnClickListener(v -> onClick.run());
        return b;
    }

    private void styleNavButton(Button b, boolean active) {
        b.setTextColor(Color.parseColor(active ? "#FFFFFF" : "#9CA3AF"));
        b.setTypeface(active ? Typeface.DEFAULT_BOLD : Typeface.DEFAULT);
        b.setBackground(roundedBox(active ? "#065F46" : "#111E1B", active ? "#10B981" : "#1E3A32", dp(10)));
    }

    private void refreshAuthState() {
        updateHeaderSubtitle();
        boolean authed = isAuthenticated();
        headerSyncBtn.setVisibility(authed ? View.VISIBLE : View.GONE);
        headerRotateBtn.setVisibility(authed ? View.VISIBLE : View.GONE);

        if (authed) {
            loginScreen.setVisibility(View.GONE);
            mainShell.setVisibility(View.VISIBLE);
            accountNameText.setText(prefs.getString(KEY_USER_NAME, "Administrator"));
            accountEmailText.setText(prefs.getString(KEY_USER_EMAIL, ""));
            settingsApiUrlInput.setText(getBaseUrl());
            settingsDirectUrlInput.setText(getDirectUrl());
            settingsCameraUrlInput.setText(getCameraBaseUrl());
            settingsRobotIdInput.setText(getRobotId());
            telemetryRobotText.setText(getRobotId());
            fetchStatus(true);
            startAutoPolling();
            if (activeTabIndex == 1) {
                startCameraLoop();
            }
        } else {
            stopAutoPolling();
            stopCameraLoop();
            setRequestedOrientation(ActivityInfo.SCREEN_ORIENTATION_UNSPECIFIED);
            mainShell.setVisibility(View.GONE);
            loginScreen.setVisibility(View.VISIBLE);
            loginServerInput.setText(prefs.getString(KEY_BASE_URL, ""));
            loginEmailInput.setText(prefs.getString(KEY_LAST_EMAIL, ""));
            loginPasswordInput.setText("");
        }
    }

    private void handleSessionExpired() {
        prefs.edit().remove(KEY_TOKEN).apply();
        showBanner("Session expired. Please sign in again.", true);
        refreshAuthState();
    }

    private void performLogin() {
        emailErrorText.setVisibility(View.GONE);
        passwordErrorText.setVisibility(View.GONE);
        statusBanner.setVisibility(View.GONE);

        String rawUrl = loginServerInput.getText().toString().trim();
        String email = loginEmailInput.getText().toString().trim();
        String password = loginPasswordInput.getText().toString();

        if (rawUrl.isEmpty()) {
            showBanner("Please enter your Laravel Server URL first.", true);
            return;
        }
        String serverUrl = normalizeUrl(rawUrl, false);
        loginServerInput.setText(serverUrl);
        prefs.edit()
                .putString(KEY_BASE_URL, serverUrl)
                .putString(KEY_LAST_EMAIL, email)
                .apply();
        updateHeaderSubtitle();

        loginSubmitBtn.setEnabled(false);
        loginSubmitBtn.setText("Signing in...");

        executor.execute(() -> {
            try {
                JSONObject payload = new JSONObject();
                payload.put("email", email);
                payload.put("password", password);
                payload.put("device_name", "RobotSys-Android-Native");

                ApiResponse res = requestApi("POST", "/api/v1/mobile/login", payload.toString(), false);
                runOnUiThread(() -> {
                    loginSubmitBtn.setEnabled(true);
                    loginSubmitBtn.setText("Sign In & Launch Controller");
                    handleLoginResponse(res);
                });
            } catch (Exception e) {
                runOnUiThread(() -> {
                    loginSubmitBtn.setEnabled(true);
                    loginSubmitBtn.setText("Sign In & Launch Controller");
                    showBanner("Cannot reach Laravel API at " + getBaseUrl() + " (" + e.getMessage() + ")", true);
                });
            }
        });
    }

    private void handleLoginResponse(ApiResponse res) {
        try {
            JSONObject json = new JSONObject(res.body);
            if (res.code == 200 && json.has("token")) {
                JSONObject user = json.optJSONObject("user");
                String userEmail = user != null ? user.optString("email", "") : "";
                prefs.edit()
                        .putString(KEY_TOKEN, json.getString("token"))
                        .putString(KEY_USER_NAME, user != null ? user.optString("name", "Administrator") : "Administrator")
                        .putString(KEY_USER_EMAIL, userEmail)
                        .putString(KEY_LAST_EMAIL, userEmail)
                        .apply();
                showBanner("Signed in securely.", false);
                refreshAuthState();
            } else if (res.code == 422) {
                JSONObject errors = json.optJSONObject("errors");
                if (errors != null) {
                    if (errors.has("email")) {
                        emailErrorText.setText(errors.getJSONArray("email").optString(0));
                        emailErrorText.setVisibility(View.VISIBLE);
                    }
                    if (errors.has("password")) {
                        passwordErrorText.setText(errors.getJSONArray("password").optString(0));
                        passwordErrorText.setVisibility(View.VISIBLE);
                    }
                } else {
                    showBanner(json.optString("message", "Validation failed."), true);
                }
            } else {
                showBanner(json.optString("message", "Sign in failed (HTTP " + res.code + ")."), true);
            }
        } catch (Exception e) {
            showBanner("Unexpected server response (HTTP " + res.code + "). Check your Server URL.", true);
        }
    }

    private void performLogout() {
        executor.execute(() -> {
            try {
                requestApi("POST", "/api/v1/mobile/logout", "{}", true);
            } catch (Exception ignored) {
            }
            runOnUiThread(() -> {
                prefs.edit().remove(KEY_TOKEN).apply();
                showBanner("Signed out.", false);
                refreshAuthState();
            });
        });
    }

    private void fetchStatus(boolean showSyncIndicator) {
        if (showSyncIndicator) {
            headerSyncBtn.setEnabled(false);
            headerSyncBtn.setText("...");
        }
        executor.execute(() -> {
            try {
                ApiResponse res = requestApi("GET",
                        "/api/v1/mobile/status?robot_id=" + Uri.encode(getRobotId()), null, true);
                runOnUiThread(() -> {
                    if (showSyncIndicator) {
                        headerSyncBtn.setEnabled(true);
                        headerSyncBtn.setText("Sync");
                    }
                    if (res.code == 401) {
                        handleSessionExpired();
                        return;
                    }
                    try {
                        JSONObject json = new JSONObject(res.body);
                        telemetryRobotText.setText(json.optString("robot_id", getRobotId()));
                        applyTelemetryJson(json.optJSONObject("telemetry"));
                    } catch (Exception ignored) {
                    }
                });
            } catch (Exception e) {
                runOnUiThread(() -> {
                    if (showSyncIndicator) {
                        headerSyncBtn.setEnabled(true);
                        headerSyncBtn.setText("Sync");
                    }
                    telemetryStatusPill.setText("Offline");
                    styleStatusPill(telemetryStatusPill, "warning");
                    telemetryUpdatedText.setText("Cannot reach " + getBaseUrl());
                });
            }
        });
    }

    private void applyTelemetryJson(JSONObject tel) {
        if (tel != null) {
            String movement = tel.optString("movement_status", "Active");
            telemetryStatusPill.setText(movement);
            String low = movement.toLowerCase(Locale.US);
            if (low.contains("stop")) {
                styleStatusPill(telemetryStatusPill, "danger");
            } else if (low.contains("idle") || low.contains("reset") || low.contains("pause")) {
                styleStatusPill(telemetryStatusPill, "warning");
            } else {
                styleStatusPill(telemetryStatusPill, "success");
            }

            int succ = tel.optInt("successful_pickup_count", 0);
            int fail = tel.optInt("failed_pickup_count", 0);
            int totalPickups = succ + fail;
            if (!tel.isNull("pickup_success_rate") && totalPickups > 0) {
                int rate = Math.max(0, Math.min(100, tel.optInt("pickup_success_rate", 0)));
                telemetrySuccessText.setText(rate + "% (" + succ + "/" + totalPickups + ")");
                updateSuccessBar(rate);
            } else {
                telemetrySuccessText.setText("--%");
                updateSuccessBar(0);
            }

            int totalWaste = tel.optInt("total_waste_count",
                    tel.optInt("plastic_waste_count", 0) + tel.optInt("general_waste_count", 0));
            int limit = Math.max(1, tel.optInt("load_capacity_limit", 20));
            int loadPct = tel.has("load_capacity_usage")
                    ? Math.max(0, Math.min(100, tel.optInt("load_capacity_usage", 0)))
                    : Math.min(100, Math.round((totalWaste * 100f) / limit));
            telemetryLoadChip.setText("Load: " + totalWaste + "/" + limit + " (" + loadPct + "%)");

            telemetryPlasticBinText.setText("Plastic: " + tel.optString("plastic_bin_level", "--"));
            telemetryGeneralBinText.setText("General: " + tel.optString("general_bin_level", "--"));
            telemetryUpdatedText.setText("Updated: " + tel.optString("updated_human", "Recently"));
        } else {
            telemetryStatusPill.setText("No Telemetry");
            styleStatusPill(telemetryStatusPill, "neutral");
            telemetrySuccessText.setText("--%");
            updateSuccessBar(0);
            telemetryLoadChip.setText("Load: 0/20 (0%)");
            telemetryPlasticBinText.setText("Plastic: --");
            telemetryGeneralBinText.setText("General: --");
            telemetryUpdatedText.setText("Waiting for robot telemetry");
        }
    }

    private void updateSuccessBar(int percent) {
        if (successBarFill == null) {
            return;
        }
        successBarFill.post(() -> {
            View parent = (View) successBarFill.getParent();
            int totalWidth = parent != null ? parent.getWidth() : 0;
            if (totalWidth > 0) {
                ViewGroup.LayoutParams lp = successBarFill.getLayoutParams();
                lp.width = Math.round(totalWidth * (percent / 100f));
                successBarFill.setLayoutParams(lp);
            }
            String colorHex = percent >= 70 ? "#10B981" : (percent >= 40 ? "#F59E0B" : (percent > 0 ? "#EF4444" : "#374151"));
            successBarFill.setBackground(roundedBox(colorHex, colorHex, dp(99)));
        });
    }

    private void confirmAndResetBins() {
        new AlertDialog.Builder(this)
                .setTitle("Empty Robot Bins?")
                .setMessage("Reset plastic waste, general waste, and reference load counts to 0% for " + getRobotId() + "?")
                .setPositiveButton("Empty Bins", (dialog, which) -> performResetBins())
                .setNegativeButton("Cancel", null)
                .show();
    }

    private void performResetBins() {
        executor.execute(() -> {
            try {
                JSONObject payload = new JSONObject();
                payload.put("robot_id", getRobotId());
                ApiResponse res = requestApi("POST", "/api/v1/mobile/bins/reset", payload.toString(), true);
                runOnUiThread(() -> {
                    if (res.code == 401) {
                        handleSessionExpired();
                        return;
                    }
                    try {
                        JSONObject json = new JSONObject(res.body);
                        boolean isError = res.code >= 400;
                        showBanner(json.optString("message", "Bins reset to 0%."), isError);
                        if (!isError) {
                            applyTelemetryJson(json.optJSONObject("telemetry"));
                        }
                    } catch (Exception e) {
                        showBanner("Bin reset response HTTP " + res.code, res.code >= 400);
                    }
                });
            } catch (Exception e) {
                runOnUiThread(() -> showBanner("Cannot reach Laravel API to reset bins.", true));
            }
        });
    }

    private void fetchCameraFrame(boolean scheduleNext) {
        if (!cameraFetchInFlight.compareAndSet(false, true)) {
            return;
        }
        executor.execute(() -> {
            boolean frameOk = false;
            long startMs = System.currentTimeMillis();
            Bitmap decoded = null;
            String sourceUsed = "Direct";
            int byteCount = 0;

            try {
                String directCamUrl = buildCameraCaptureUrl(getCameraBaseUrl());
                byte[] bytes = null;
                try {
                    bytes = fetchImageBytes(directCamUrl, null);
                } catch (Exception ignored) {
                    bytes = null;
                }

                if (bytes == null && !getBaseUrl().isEmpty() && isAuthenticated()) {
                    sourceUsed = "Proxy";
                    try {
                        bytes = fetchImageBytes(getBaseUrl() + "/api/v1/mobile/camera/snapshot", prefs.getString(KEY_TOKEN, ""));
                    } catch (Exception ignored) {
                        bytes = null;
                    }
                }

                if (bytes != null && bytes.length > 0) {
                    decoded = BitmapFactory.decodeByteArray(bytes, 0, bytes.length);
                    byteCount = bytes.length;
                }

                final Bitmap finalBmp = decoded;
                final String finalSource = sourceUsed;
                final int finalBytes = byteCount;
                final long elapsed = Math.max(1L, System.currentTimeMillis() - startMs);

                if (finalBmp != null) {
                    frameOk = true;
                    long nowMs = System.currentTimeMillis();
                    float fps = lastCameraFrameTimestamp > 0
                            ? Math.min(30f, 1000f / Math.max(50L, nowMs - lastCameraFrameTimestamp))
                            : 0f;
                    lastCameraFrameTimestamp = nowMs;

                    runOnUiThread(() -> {
                        if (cameraPreviewImage != null) {
                            cameraPreviewImage.setImageBitmap(finalBmp);
                        }
                        if (cameraPlaceholderText != null) {
                            cameraPlaceholderText.setVisibility(View.GONE);
                        }
                        if (cameraLivePill != null) {
                            if (cameraLiveEnabled && fps > 0.1f) {
                                cameraLivePill.setText(String.format(Locale.US, "Live • %.1f FPS", fps));
                            } else {
                                cameraLivePill.setText("Snapshot OK");
                            }
                            styleStatusPill(cameraLivePill, "success");
                        }
                        if (cameraMetaText != null) {
                            cameraMetaText.setText(String.format(Locale.US, "%dx%d • %d ms • %s (%.1f KB)",
                                    finalBmp.getWidth(), finalBmp.getHeight(), elapsed, finalSource, finalBytes / 1024f));
                        }
                    });
                } else {
                    runOnUiThread(() -> {
                        if (cameraLivePill != null) {
                            cameraLivePill.setText("CAM Offline");
                            styleStatusPill(cameraLivePill, "warning");
                        }
                        if (cameraMetaText != null) {
                            cameraMetaText.setText("Check ESP32-CAM at " + getCameraBaseUrl());
                        }
                    });
                }
            } finally {
                cameraFetchInFlight.set(false);
                if (scheduleNext && cameraLiveEnabled && activeTabIndex == 1 && isAuthenticated()) {
                    mainHandler.removeCallbacks(cameraLoopRunnable);
                    mainHandler.postDelayed(cameraLoopRunnable, frameOk ? CAMERA_FRAME_DELAY_MS : 1200L);
                }
            }
        });
    }

    private byte[] fetchImageBytes(String targetUrl, String bearerToken) throws Exception {
        HttpURLConnection conn = null;
        try {
            URL url = new URL(targetUrl);
            conn = (HttpURLConnection) url.openConnection();
            conn.setRequestMethod("GET");
            conn.setConnectTimeout(2500);
            conn.setReadTimeout(3500);
            conn.setRequestProperty("Cache-Control", "no-cache");
            conn.setRequestProperty("Accept", "image/*, application/json");
            if (bearerToken != null && !bearerToken.isEmpty()) {
                conn.setRequestProperty("Authorization", "Bearer " + bearerToken);
            }
            int code = conn.getResponseCode();
            if (code < 200 || code >= 300) {
                return null;
            }
            String contentType = conn.getContentType();
            if (contentType != null && contentType.toLowerCase(Locale.US).contains("application/json")) {
                return null;
            }
            try (InputStream is = conn.getInputStream();
                 ByteArrayOutputStream baos = new ByteArrayOutputStream()) {
                byte[] buffer = new byte[8192];
                int read;
                int total = 0;
                while ((read = is.read(buffer)) != -1) {
                    total += read;
                    if (total > MAX_CAMERA_BYTES) {
                        return null;
                    }
                    baos.write(buffer, 0, read);
                }
                return baos.toByteArray();
            }
        } finally {
            if (conn != null) {
                conn.disconnect();
            }
        }
    }

    private void sendApiCommand(String command, boolean silentOnOffline) {
        executor.execute(() -> {
            try {
                JSONObject payload = new JSONObject();
                payload.put("robot_id", getRobotId());
                payload.put("command", command);
                ApiResponse res = requestApi("POST", "/api/v1/mobile/commands", payload.toString(), true);
                runOnUiThread(() -> {
                    if (res.code == 401) {
                        handleSessionExpired();
                        return;
                    }
                    try {
                        JSONObject json = new JSONObject(res.body);
                        boolean isError = res.code >= 400;
                        if (isError && silentOnOffline && res.code == 409) {
                            return;
                        }
                        showBanner(json.optString("message", "Command " + command + " queued."), isError);
                    } catch (Exception e) {
                        if (!silentOnOffline) {
                            showBanner("Command response HTTP " + res.code, res.code >= 400);
                        }
                    }
                });
            } catch (Exception e) {
                if (!silentOnOffline) {
                    runOnUiThread(() -> showBanner("Cloud queue offline for " + command + " (direct Wi-Fi still active).", true));
                }
            }
        });
    }

    private void sendDirectCommand(String cmd) {
        sendDirectPath("/cmd?c=" + Uri.encode(cmd), cmd);
    }

    private void sendDirectPath(String path, String label) {
        String sendingMsg = "Sending " + label + "...";
        directStatusText.setTextColor(Color.parseColor("#6EE7B7"));
        directStatusText.setText(sendingMsg);
        if (cameraActionStatusText != null) {
            cameraActionStatusText.setTextColor(Color.parseColor("#6EE7B7"));
            cameraActionStatusText.setText("Direct command: " + sendingMsg);
        }
        executor.execute(() -> {
            HttpURLConnection conn = null;
            try {
                URL url = new URL(getDirectUrl() + path);
                conn = (HttpURLConnection) url.openConnection();
                conn.setRequestMethod("GET");
                conn.setConnectTimeout(2500);
                conn.setReadTimeout(2500);
                int code = conn.getResponseCode();
                runOnUiThread(() -> {
                    String color = code == 200 ? "#6EE7B7" : "#FCD34D";
                    String msg = code == 200 ? "Sent: " + label : "ESP32 HTTP " + code;
                    directStatusText.setTextColor(Color.parseColor(color));
                    directStatusText.setText(msg);
                    if (cameraActionStatusText != null) {
                        cameraActionStatusText.setTextColor(Color.parseColor(color));
                        cameraActionStatusText.setText("Direct command: " + msg);
                    }
                });
            } catch (Exception e) {
                runOnUiThread(() -> {
                    directStatusText.setTextColor(Color.parseColor("#FCA5A5"));
                    directStatusText.setText("ESP32 AP unreachable");
                    if (cameraActionStatusText != null) {
                        cameraActionStatusText.setTextColor(Color.parseColor("#FCA5A5"));
                        cameraActionStatusText.setText("Direct command: ESP32 AP unreachable (" + getDirectUrl() + ")");
                    }
                });
            } finally {
                if (conn != null) {
                    conn.disconnect();
                }
            }
        });
    }

    private ApiResponse requestApi(String method, String path, String jsonBody, boolean withAuth) throws Exception {
        HttpURLConnection conn = null;
        try {
            URL url = new URL(getBaseUrl() + path);
            conn = (HttpURLConnection) url.openConnection();
            conn.setRequestMethod(method);
            conn.setConnectTimeout(6000);
            conn.setReadTimeout(6000);
            conn.setRequestProperty("Accept", "application/json");
            conn.setRequestProperty("Content-Type", "application/json");
            if (withAuth) {
                conn.setRequestProperty("Authorization", "Bearer " + prefs.getString(KEY_TOKEN, ""));
            }
            if (jsonBody != null) {
                conn.setDoOutput(true);
                byte[] bytes = jsonBody.getBytes(StandardCharsets.UTF_8);
                try (OutputStream os = conn.getOutputStream()) {
                    os.write(bytes);
                }
            }
            int code = conn.getResponseCode();
            InputStream is = code >= 400 ? conn.getErrorStream() : conn.getInputStream();
            StringBuilder sb = new StringBuilder();
            if (is != null) {
                try (BufferedReader br = new BufferedReader(new InputStreamReader(is, StandardCharsets.UTF_8))) {
                    String line;
                    while ((line = br.readLine()) != null) {
                        sb.append(line);
                    }
                }
            }
            return new ApiResponse(code, sb.toString());
        } finally {
            if (conn != null) {
                conn.disconnect();
            }
        }
    }

    private static class ApiResponse {
        final int code;
        final String body;

        ApiResponse(int code, String body) {
            this.code = code;
            this.body = body;
        }
    }

    private String normalizeUrl(String raw, boolean preferHttp) {
        String cleaned = raw == null ? "" : raw.replaceAll("\\s+", "").replaceAll("/+$", "");
        if (cleaned.isEmpty()) {
            return preferHttp ? DEFAULT_DIRECT_URL : "";
        }
        if (!cleaned.startsWith("http://") && !cleaned.startsWith("https://")) {
            boolean isLocal = preferHttp
                    || cleaned.startsWith("192.168.")
                    || cleaned.startsWith("10.")
                    || cleaned.startsWith("172.")
                    || cleaned.startsWith("127.")
                    || cleaned.startsWith("localhost");
            cleaned = (isLocal ? "http://" : "https://") + cleaned;
        }
        return cleaned;
    }

    private String buildCameraCaptureUrl(String base) {
        String cleaned = (base == null ? DEFAULT_CAMERA_URL : base).replaceAll("/+$", "");
        if (cleaned.isEmpty()) {
            cleaned = DEFAULT_CAMERA_URL;
        }
        if (cleaned.endsWith("/capture") || cleaned.endsWith("/snapshot")) {
            return cleaned;
        }
        return cleaned + "/capture";
    }

    private boolean isAuthenticated() {
        String token = prefs.getString(KEY_TOKEN, "");
        return token != null && !token.isEmpty();
    }

    private String getBaseUrl() {
        return prefs.getString(KEY_BASE_URL, "").replaceAll("/+$", "");
    }

    private String getDirectUrl() {
        String url = prefs.getString(KEY_DIRECT_URL, DEFAULT_DIRECT_URL).replaceAll("/+$", "");
        return url.isEmpty() ? DEFAULT_DIRECT_URL : url;
    }

    private String getCameraBaseUrl() {
        String url = prefs.getString(KEY_CAMERA_URL, DEFAULT_CAMERA_URL).replaceAll("/+$", "");
        return url.isEmpty() ? DEFAULT_CAMERA_URL : url;
    }

    private String getRobotId() {
        String id = prefs.getString(KEY_ROBOT_ID, "ROBOT-001");
        return id != null && !id.isEmpty() ? id : "ROBOT-001";
    }

    private void updateHeaderSubtitle() {
        String base = getBaseUrl().replaceFirst("^https?://", "");
        if (base.isEmpty()) {
            headerSubtitle.setText("Dual-Hand Robotics Controller");
        } else {
            headerSubtitle.setText(getRobotId() + " • " + base);
        }
    }

    private void showBanner(String message, boolean isError) {
        if (hideBannerRunnable != null) {
            mainHandler.removeCallbacks(hideBannerRunnable);
        }
        statusBanner.setText(message);
        statusBanner.setTextColor(Color.parseColor(isError ? "#991B1B" : "#065F46"));
        statusBanner.setBackgroundColor(Color.parseColor(isError ? "#FEF2F2" : "#ECFDF5"));
        statusBanner.setVisibility(View.VISIBLE);
        hideBannerRunnable = () -> statusBanner.setVisibility(View.GONE);
        mainHandler.postDelayed(hideBannerRunnable, isError ? 5000L : 3500L);
    }

    private void styleStatusPill(TextView pill, String tone) {
        if ("success".equals(tone)) {
            pill.setTextColor(Color.parseColor("#065F46"));
            pill.setBackground(roundedBox("#ECFDF5", "#A7F3D0", dp(99)));
        } else if ("danger".equals(tone)) {
            pill.setTextColor(Color.parseColor("#991B1B"));
            pill.setBackground(roundedBox("#FEF2F2", "#FECACA", dp(99)));
        } else if ("warning".equals(tone)) {
            pill.setTextColor(Color.parseColor("#92400E"));
            pill.setBackground(roundedBox("#FFFBEB", "#FDE68A", dp(99)));
        } else {
            pill.setTextColor(Color.parseColor("#52525B"));
            pill.setBackground(roundedBox("#F4F4F5", "#E4E4E7", dp(99)));
        }
    }

    private TextView createDarkMetricChip(String text) {
        TextView tv = new TextView(this);
        tv.setText(text);
        tv.setTextColor(Color.parseColor("#E5E7EB"));
        tv.setTextSize(TypedValue.COMPLEX_UNIT_SP, 10);
        tv.setTypeface(Typeface.DEFAULT_BOLD);
        tv.setGravity(Gravity.CENTER);
        tv.setPadding(dp(6), dp(6), dp(6), dp(6));
        tv.setBackground(roundedBox("#09110F", "#1F352E", dp(10)));
        return tv;
    }

    private LinearLayout createDarkCard(String fillHex, String strokeHex) {
        LinearLayout card = new LinearLayout(this);
        card.setOrientation(LinearLayout.VERTICAL);
        card.setPadding(dp(12), dp(12), dp(12), dp(12));
        card.setBackground(roundedBox(fillHex, strokeHex, dp(16)));
        return card;
    }

    private LinearLayout createLightCard() {
        LinearLayout card = new LinearLayout(this);
        card.setOrientation(LinearLayout.VERTICAL);
        card.setPadding(dp(16), dp(16), dp(16), dp(16));
        card.setBackground(roundedBox("#FFFFFF", "#E4E4E7", dp(16)));
        return card;
    }

    private TextView createFieldLabel(String text) {
        TextView tv = new TextView(this);
        tv.setText(text);
        tv.setTextColor(Color.parseColor("#27272A"));
        tv.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        tv.setTypeface(Typeface.DEFAULT_BOLD);
        return tv;
    }

    private TextView createErrorText() {
        TextView tv = new TextView(this);
        tv.setTextColor(Color.parseColor("#DC2626"));
        tv.setTextSize(TypedValue.COMPLEX_UNIT_SP, 12);
        tv.setVisibility(View.GONE);
        return tv;
    }

    private EditText createInput(String initial, String hint, int inputType) {
        EditText et = new EditText(this);
        et.setText(initial);
        et.setHint(hint);
        et.setHintTextColor(Color.parseColor("#A1A1AA"));
        et.setInputType(inputType);
        et.setTextColor(Color.parseColor("#18181B"));
        et.setTextSize(TypedValue.COMPLEX_UNIT_SP, 14);
        et.setPadding(dp(12), dp(11), dp(12), dp(11));
        et.setBackground(roundedBox("#FFFFFF", "#D4D4D8", dp(12)));
        return et;
    }

    private Button createButton(String label, String fillHex, String textHex, String strokeHex, int radiusPx, int textSp) {
        Button b = new Button(this);
        b.setText(label);
        b.setAllCaps(false);
        b.setGravity(Gravity.CENTER);
        b.setMinHeight(0);
        b.setMinimumHeight(0);
        b.setPadding(dp(6), dp(2), dp(6), dp(2));
        b.setTextSize(TypedValue.COMPLEX_UNIT_SP, textSp);
        b.setTypeface(Typeface.DEFAULT_BOLD);
        b.setTextColor(Color.parseColor(textHex));
        b.setBackground(roundedBox(fillHex, strokeHex, radiusPx));
        return b;
    }

    private GradientDrawable roundedBox(String fillHex, String strokeHex, int radiusPx) {
        GradientDrawable d = new GradientDrawable();
        d.setColor(Color.parseColor(fillHex));
        d.setCornerRadius(radiusPx);
        d.setStroke(dp(1), Color.parseColor(strokeHex));
        return d;
    }

    private LinearLayout.LayoutParams topMarginLp(int topMargin) {
        LinearLayout.LayoutParams lp = new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT);
        lp.topMargin = topMargin;
        return lp;
    }

    private int dp(int value) {
        return Math.round(TypedValue.applyDimension(
                TypedValue.COMPLEX_UNIT_DIP, value, getResources().getDisplayMetrics()));
    }
}
