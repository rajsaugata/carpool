package agent

// Param describes one JSON field an api.php action reads from its body.
type Param struct {
	Name     string
	Type     string // string | integer | number | boolean | integer_array | object
	Desc     string
	Required bool
	Enum     []string
}

// Tool is one api.php action exposed to the agent.
type Tool struct {
	Action string
	Desc   string
	Params []Param
	// Write marks actions that change data or notify people. They need the
	// user's confirmation before they run (unless --yes).
	Write bool
	// DateFilter lets the agent pass from/to to trim the (large) schedule
	// response on the client side.
	DateFilter bool
}

var (
	pID      = Param{Name: "id", Type: "integer", Desc: "Row id.", Required: true}
	pLeg     = Param{Name: "leg", Type: "string", Desc: "Trip leg: kc = morning K->C, ck = evening C->K.", Required: true, Enum: []string{"kc", "ck"}}
	pDayID   = Param{Name: "day_id", Type: "integer", Desc: "Id of the day on the board (from admin_schedule).", Required: true}
	pReason  = Param{Name: "reason", Type: "string", Desc: "Optional reason shown to the passenger."}
	pRate    = Param{Name: "rate", Type: "number", Desc: "Fare in rupees for this seat. Omit to use the passenger's default rate."}
	pDate    = Param{Name: "date", Type: "string", Desc: "Date as YYYY-MM-DD.", Required: true}
	pAmount  = Param{Name: "amount", Type: "number", Desc: "Amount in rupees.", Required: true}
	pTime    = Param{Name: "time", Type: "string", Desc: "Time like 8:30 AM.", Required: true}
	pBoolVal = Param{Name: "value", Type: "boolean", Desc: "true to set, false to clear.", Required: true}
)

// Tools is the curated set of carpool actions the agent can call directly.
// Everything else in api.php is reachable through the carpool_api tool.
var Tools = []Tool{
	// ---- read ----
	{Action: "admin_status", Desc: "Check whether the CLI is logged in as admin, and the admin's name."},
	{Action: "admin_schedule", DateFilter: true, Desc: "The full admin board: every day (published or draft) with ids, kc/ck times, published/finalized/cancelled flags, passengers per leg with seat ids, rates and paid flags; plus users (passenger accounts), pending_requests, weekday defaults and a payment collection summary. Large: pass from/to to limit days."},
	{Action: "schedule", DateFilter: true, Desc: "The public board passengers see (published days only)."},
	{Action: "roster", Desc: "Public passenger roster."},
	{Action: "admin_request_history", Desc: "Seat requests history (pending, assigned, declined) with ids."},
	{Action: "payment_submissions_list", Desc: "Payment submissions from passengers (UPI etc.) with status pending/confirmed/rejected."},
	{Action: "password_reset_requests_list", Desc: "Passenger 'forgot password' requests awaiting review."},
	{Action: "expense_list", Desc: "Car expenses log (fuel, tolls, service)."},
	{Action: "trip_active", Desc: "The trip currently being driven, if any."},
	{Action: "trip_log_list", Desc: "Past trips with distance and timings."},
	{Action: "admin_chat_list", Desc: "Passenger chat threads with unread counts."},
	{Action: "admin_chat_history", Desc: "Messages in one passenger's chat thread.", Params: []Param{{Name: "user_id", Type: "integer", Desc: "Passenger user id.", Required: true}}},
	{Action: "admin_activity_log", Desc: "Recent admin actions (audit log)."},
	{Action: "admin_analytics", Desc: "Usage analytics summary for the app."},

	// ---- days and weeks ----
	{Action: "generate_week", Write: true, Desc: "Create draft days for the week starting on a date, from the weekday defaults.", Params: []Param{{Name: "start", Type: "string", Desc: "First date of the week, YYYY-MM-DD.", Required: true}}},
	{Action: "add_day", Write: true, Desc: "Add one day to the board as a draft.", Params: []Param{pDate, {Name: "kc_time", Type: "string", Desc: "Morning K->C time, e.g. 8:30 AM."}, {Name: "ck_time", Type: "string", Desc: "Evening C->K time, e.g. 6:00 PM."}}},
	{Action: "update_day_time", Write: true, Desc: "Change one leg's departure time for a day.", Params: []Param{pID, pLeg, pTime}},
	{Action: "delete_day", Write: true, Desc: "Delete a day and its seats from the board.", Params: []Param{pID}},
	{Action: "set_published", Write: true, Desc: "Publish (show to passengers) or unpublish one day.", Params: []Param{pID, pBoolVal}},
	{Action: "publish_all_draft", Write: true, Desc: "Publish every draft day at once (sends WhatsApp/push notices)."},
	{Action: "set_finalized", Write: true, Desc: "Lock (finalize) or unlock one leg's roster for a day.", Params: []Param{pID, pLeg, pBoolVal}},
	{Action: "finalize_all_published", Write: true, Desc: "Finalize every published day's rosters."},
	{Action: "set_trip_cancelled", Write: true, Desc: "Cancel one leg of a day's trip (notifies passengers).", Params: []Param{pID, pLeg}},
	{Action: "save_defaults", Write: true, Desc: "Save weekday defaults used by generate_week. Send all seven days.", Params: []Param{{Name: "defaults", Type: "object", Required: true, Desc: `Map keyed by Sun..Sat, each {"active": bool, "kc_time": "8:30 AM", "ck_time": "6:00 PM"}.`}}},

	// ---- seats ----
	{Action: "add_passenger", Write: true, Desc: "Put a passenger on a day's leg. Give user_id for a registered passenger, or just a name for a guest.", Params: []Param{pDayID, pLeg, {Name: "user_id", Type: "integer", Desc: "Passenger account id (from users in admin_schedule)."}, {Name: "name", Type: "string", Desc: "Name, for a guest without an account."}, pRate}},
	{Action: "update_passenger", Write: true, Desc: "Edit a seat's name or rate.", Params: []Param{{Name: "id", Type: "integer", Desc: "Seat (passenger row) id.", Required: true}, {Name: "name", Type: "string", Desc: "New name."}, pRate}},
	{Action: "remove_passenger", Write: true, Desc: "Remove a seat.", Params: []Param{{Name: "id", Type: "integer", Desc: "Seat (passenger row) id.", Required: true}}},
	{Action: "set_passenger_paid", Write: true, Desc: "Mark a seat paid or unpaid.", Params: []Param{{Name: "id", Type: "integer", Desc: "Seat id.", Required: true}, {Name: "paid", Type: "boolean", Desc: "true = paid.", Required: true}}},
	{Action: "passenger_confirm", Write: true, Desc: "Confirm a tentative seat.", Params: []Param{{Name: "id", Type: "integer", Desc: "Seat id.", Required: true}}},
	{Action: "passenger_make_tentative", Write: true, Desc: "Mark a seat as tentative.", Params: []Param{{Name: "id", Type: "integer", Desc: "Seat id.", Required: true}}},

	// ---- requests ----
	{Action: "request_assign", Write: true, Desc: "Approve a pending seat request and give the passenger the seat.", Params: []Param{{Name: "request_id", Type: "integer", Desc: "Request id.", Required: true}, pRate, {Name: "tentative", Type: "boolean", Desc: "Seat as tentative instead of confirmed."}}},
	{Action: "request_decline", Write: true, Desc: "Decline one pending seat request.", Params: []Param{{Name: "id", Type: "integer", Desc: "Request id.", Required: true}, pReason}},
	{Action: "request_decline_bulk", Write: true, Desc: "Decline several pending requests.", Params: []Param{{Name: "ids", Type: "integer_array", Desc: "Request ids.", Required: true}, pReason}},
	{Action: "request_acknowledge", Write: true, Desc: "Acknowledge a request (tell the passenger it has been seen).", Params: []Param{{Name: "id", Type: "integer", Desc: "Request id.", Required: true}}},
	{Action: "request_delete", Write: true, Desc: "Delete a request record.", Params: []Param{{Name: "id", Type: "integer", Desc: "Request id.", Required: true}}},

	// ---- passengers (user accounts) ----
	{Action: "user_add", Write: true, Desc: "Create a passenger account.", Params: []Param{{Name: "name", Type: "string", Desc: "Full name.", Required: true}, {Name: "whatsapp_number", Type: "string", Desc: "WhatsApp number (their login)."}, {Name: "default_rate", Type: "number", Desc: "Default fare in rupees."}, {Name: "boarding_point", Type: "string", Desc: "Pickup point."}, {Name: "drop_point", Type: "string", Desc: "Drop point."}, {Name: "gender", Type: "string", Enum: []string{"Male", "Female", "Other"}, Desc: "Gender."}}},
	{Action: "user_update", Write: true, Desc: "Edit a passenger account. Send the fields to change plus id.", Params: []Param{{Name: "id", Type: "integer", Desc: "User id.", Required: true}, {Name: "name", Type: "string", Desc: "Full name."}, {Name: "whatsapp_number", Type: "string", Desc: "WhatsApp number."}, {Name: "default_rate", Type: "number", Desc: "Default fare."}, {Name: "boarding_point", Type: "string", Desc: "Pickup point."}, {Name: "drop_point", Type: "string", Desc: "Drop point."}, {Name: "gender", Type: "string", Enum: []string{"Male", "Female", "Other"}, Desc: "Gender."}, {Name: "active", Type: "boolean", Desc: "false deactivates the account."}}},
	{Action: "user_delete", Write: true, Desc: "Delete a passenger account.", Params: []Param{{Name: "id", Type: "integer", Desc: "User id.", Required: true}}},
	{Action: "password_reset_review", Write: true, Desc: "Approve or reject a passenger's password reset request.", Params: []Param{{Name: "id", Type: "integer", Desc: "Reset request id.", Required: true}, {Name: "decision", Type: "string", Enum: []string{"approve", "reject"}, Required: true, Desc: "Decision."}, pReason}},

	// ---- money ----
	{Action: "payment_review", Write: true, Desc: "Confirm or reject a passenger's payment submission (confirm marks the seat paid).", Params: []Param{{Name: "id", Type: "integer", Desc: "Submission id.", Required: true}, {Name: "decision", Type: "string", Enum: []string{"confirm", "reject"}, Required: true, Desc: "Decision."}, pReason}},
	{Action: "expense_add", Write: true, Desc: "Log a car expense.", Params: []Param{pDate, pAmount, {Name: "description", Type: "string", Desc: "What it was for.", Required: true}}},
	{Action: "expense_update", Write: true, Desc: "Edit an expense.", Params: []Param{pID, pDate, pAmount, {Name: "description", Type: "string", Desc: "What it was for.", Required: true}}},
	{Action: "expense_delete", Write: true, Desc: "Delete an expense.", Params: []Param{pID}},

	// ---- trips ----
	{Action: "trip_start", Write: true, Desc: "Start driving a day's leg (passengers see live progress).", Params: []Param{pDayID, pLeg}},
	{Action: "trip_end", Write: true, Desc: "End the active trip.", Params: []Param{{Name: "id", Type: "integer", Desc: "Trip id from trip_active.", Required: true}, {Name: "distance_km", Type: "number", Desc: "Distance driven, km."}, {Name: "distance_source", Type: "string", Enum: []string{"manual", "gps"}, Desc: "Use manual when the user typed the distance."}}},
	{Action: "trip_discard", Write: true, Desc: "Discard an active trip without logging it.", Params: []Param{{Name: "id", Type: "integer", Desc: "Trip id.", Required: true}}},
	{Action: "trip_set_distance", Write: true, Desc: "Correct a logged trip's distance.", Params: []Param{{Name: "id", Type: "integer", Desc: "Trip id.", Required: true}, {Name: "distance_km", Type: "number", Desc: "Distance, km.", Required: true}}},

	// ---- messages ----
	{Action: "set_announcement", Write: true, Desc: "Set (or clear with empty text) the banner announcement all passengers see.", Params: []Param{{Name: "text", Type: "string", Desc: "Announcement text; empty clears it.", Required: true}}},
	{Action: "notify_booking_open", Write: true, Desc: "Notify all passengers that booking is open."},
	{Action: "notify_trip_started", Write: true, Desc: "Notify a leg's passengers that the trip has started.", Params: []Param{pDayID, pLeg}},
	{Action: "admin_chat_send", Write: true, Desc: "Send a chat message to one passenger.", Params: []Param{{Name: "user_id", Type: "integer", Desc: "Passenger user id.", Required: true}, {Name: "message", Type: "string", Desc: "Message text.", Required: true}}},
}

// RawToolName is the escape-hatch tool for any other api.php action.
const RawToolName = "carpool_api"

// blockedRaw are actions the agent must never call through carpool_api:
// they would change the CLI's own login or credentials.
var blockedRaw = map[string]bool{
	"login": true, "logout": true, "my_login": true, "my_logout": true,
	"admin_change_password": true, "my_change_password": true,
	"admin_reset_passenger_password": true,
	"webauthn_login_options":         true, "webauthn_login_verify": true,
	"face_login_verify": true, "user_signup": true,
}

func findTool(action string) (Tool, bool) {
	for _, t := range Tools {
		if t.Action == action {
			return t, true
		}
	}
	return Tool{}, false
}
