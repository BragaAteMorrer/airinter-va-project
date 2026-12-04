export type WeatherStation = {
icao?: string | null;
metar?: {
category?: string | null;
wind?: {
direction?: number | null;
variable?: boolean;
speed_kt?: number | null;
gust_kt?: number | null;
} | null;
qnh_hpa?: number | null;
} | null;
recommended_runway?: {
ident?: string | null;
headwind_kt?: number | null;
crosswind_kt?: number | null;
} | null;
};

type OperationalWeather = {
status?: string | null;
sigmet_status?: string | null;
stations?: {
departure?: WeatherStation | null;
arrival?: WeatherStation | null;
alternate?: WeatherStation | null;
} | null;
summary?: {
worst_category?: string | null;
sigmet_count?: number | null;
arrival_runway?: string | null;
} | null;
sigmets?: Array<{ hazard?: string | null; fir?: string | null; raw?: string | null }> | null;
};

export type HermesEnvelope = {
version?: number;
requestId?: string;
ok?: boolean;
error?: string;
generatedAt?: string;
context?: {
operationId?: string | null;
pirepId?: string | null;
flightIdent?: string | null;
departure?: string | null;
arrival?: string | null;
alternate?: string | null;
route?: string | null;
aircraftRegistration?: string | null;
aircraftIcao?: string | null;
aircraftModel?: string | null;
passengers?: number | null;
flightLevel?: number | null;
costIndex?: string | null;
blockFuel?: number | null;
estimatedTimeEnroute?: number | null;
ofpSource?: string | null;
dispatchStatus?: string | null;
weather?: OperationalWeather | null;
} | null;
state?: {
hermesConnected?: boolean;
simulator?: {
id?: string | null;
linkState?: string | null;
connector?: string | null;
name?: string | null;
commBusAvailable?: boolean;
} | null;
flight?: {
phase?: string | null;
recording?: boolean;
distance?: number;
fuelUsed?: number;
pausedSeconds?: number;
} | null;
telemetry?: {
altitude?: number | null;
agl?: number | null;
ias?: number | null;
gs?: number | null;
heading?: number | null;
vs?: number | null;
fuel?: number | null;
grossWeight?: number | null;
onGround?: boolean | null;
paused?: boolean | null;
} | null;
review?: {
readyToFile?: boolean;
distance?: number;
airborneMinutes?: number;
blockMinutes?: number;
fuelUsed?: number;
landingRate?: number | null;
pauseCount?: number;
pausedSeconds?: number;
} | null;
pending?: number;
recoveryAvailable?: boolean;
warning?: string | null;
} | null;
};

