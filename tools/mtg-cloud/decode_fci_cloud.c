#define _GNU_SOURCE
#include <netcdf.h>
#include <proj.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <math.h>
#include <sys/stat.h>
#include <sys/types.h>
#include <errno.h>
#include <limits.h>

#define TILE_SIZE 1024
#define MAX_GRID 10000
#define WEB_MERCATOR_HALF_WORLD 20037508.342789244

static void fail(const char *message) {
    fprintf(stderr, "GaugeIQ FCI cloud decoder: %s\n", message);
    exit(1);
}

static void nc_check(int status, const char *message) {
    if (status != NC_NOERR) {
        fprintf(stderr, "GaugeIQ FCI cloud decoder: %s: %s\n", message, nc_strerror(status));
        exit(1);
    }
}

static double get_double_attribute(int ncid, int varid, const char *name) {
    double value = 0.0;
    nc_check(nc_get_att_double(ncid, varid, name, &value), name);
    if (!isfinite(value)) fail("non-finite projection/axis attribute");
    return value;
}

static int ensure_directory(const char *path) {
    char buffer[PATH_MAX];
    size_t length = strlen(path);
    if (length == 0 || length >= sizeof(buffer)) return 0;
    memcpy(buffer, path, length + 1);
    for (char *p = buffer + 1; *p; p++) {
        if (*p != '/') continue;
        *p = '\0';
        if (mkdir(buffer, 0750) != 0 && errno != EEXIST) return 0;
        *p = '/';
    }
    if (mkdir(buffer, 0750) != 0 && errno != EEXIST) return 0;
    struct stat st;
    return stat(buffer, &st) == 0 && S_ISDIR(st.st_mode);
}

static void require_enum_byte(int ncid, int varid, const char *name) {
    nc_type type = NC_NAT;
    nc_check(nc_inq_vartype(ncid, varid, &type), "read enum variable type");
    if (type < NC_FIRSTUSERTYPEID) {
        char message[256];
        snprintf(message, sizeof(message), "%s is not an enumerated NetCDF variable", name);
        fail(message);
    }
    char type_name[NC_MAX_NAME + 1] = {0};
    size_t type_size = 0, member_count = 0;
    nc_type base_type = NC_NAT;
    int class_id = 0;
    nc_check(nc_inq_user_type(ncid, type, type_name, &type_size, &base_type, &member_count, &class_id),
             "inspect NetCDF enum type");
    if (class_id != NC_ENUM || type_size != 1 || (base_type != NC_BYTE && base_type != NC_UBYTE)) {
        char message[256];
        snprintf(message, sizeof(message), "%.32s enum representation is unsupported (type=%.32s size=%zu base=%d class=%d)",
                 name, type_name, type_size, (int)base_type, class_id);
        fail(message);
    }
}

static int has_enum_member(int ncid, int varid, const char *needle, int expected_value) {
    nc_type type = NC_NAT;
    nc_check(nc_inq_vartype(ncid, varid, &type), "read enum type");
    char type_name[NC_MAX_NAME + 1] = {0};
    size_t type_size = 0, member_count = 0;
    nc_type base_type = NC_NAT;
    int class_id = 0;
    nc_check(nc_inq_user_type(ncid, type, type_name, &type_size, &base_type, &member_count, &class_id),
             "inspect enum members");
    for (size_t i = 0; i < member_count; i++) {
        char member_name[NC_MAX_NAME + 1] = {0};
        unsigned char raw_value = 0;
        nc_check(nc_inq_enum_member(ncid, type, (int)i, member_name, &raw_value), "read enum member");
        int value = base_type == NC_BYTE ? (int)(int8_t)raw_value : (int)raw_value;
        if (value == expected_value && strcasestr(member_name, needle) != NULL) return 1;
    }
    return 0;
}

static void read_tiles(const char *path, int **values, size_t *count) {
    FILE *file = fopen(path, "r");
    if (!file) fail("cannot open tile list");
    size_t capacity = 16;
    int *tiles = (int *)malloc(capacity * 3 * sizeof(int));
    if (!tiles) fail("out of memory for tile list");
    *count = 0;
    int z, x, y;
    while (fscanf(file, "%d %d %d", &z, &x, &y) == 3) {
        if (z < 0 || z > 10) fail("tile zoom is outside supported range");
        int tile_count = 1 << z;
        if (x < 0 || y < 0 || x >= tile_count || y >= tile_count) fail("tile coordinate is invalid");
        if (*count == capacity) {
            capacity *= 2;
            int *next = (int *)realloc(tiles, capacity * 3 * sizeof(int));
            if (!next) fail("out of memory growing tile list");
            tiles = next;
        }
        tiles[*count * 3] = z;
        tiles[*count * 3 + 1] = x;
        tiles[*count * 3 + 2] = y;
        (*count)++;
    }
    if (ferror(file)) fail("could not read tile list");
    fclose(file);
    if (*count == 0) fail("tile list is empty");
    *values = tiles;
}

int main(int argc, char **argv) {
    if (argc != 4) {
        fprintf(stderr, "Usage: %s <FCI-CLM.nc> <z-x-y-tile-list.txt> <output-directory>\n", argv[0]);
        return 2;
    }
    const char *input_path = argv[1];
    const char *tile_list_path = argv[2];
    const char *output_root = argv[3];

    int *tiles = NULL;
    size_t tile_count = 0;
    read_tiles(tile_list_path, &tiles, &tile_count);
    if (!ensure_directory(output_root)) fail("cannot create output directory");

    int ncid = -1, cloud_var = -1, quality_var = -1, x_var = -1, y_var = -1, projection_var = -1;
    nc_check(nc_open(input_path, NC_NOWRITE, &ncid), "open NetCDF product");
    nc_check(nc_inq_varid(ncid, "cloud_state", &cloud_var), "find cloud_state");
    nc_check(nc_inq_varid(ncid, "quality_overall_processing", &quality_var), "find quality_overall_processing");
    nc_check(nc_inq_varid(ncid, "x", &x_var), "find x coordinate");
    nc_check(nc_inq_varid(ncid, "y", &y_var), "find y coordinate");
    nc_check(nc_inq_varid(ncid, "mtg_geos_projection", &projection_var), "find MTG geostationary projection");

    require_enum_byte(ncid, cloud_var, "cloud_state");
    require_enum_byte(ncid, quality_var, "quality_overall_processing");
    if (!has_enum_member(ncid, cloud_var, "free", 1) ||
        !has_enum_member(ncid, cloud_var, "contaminated", 2) ||
        !has_enum_member(ncid, cloud_var, "filled", 3) ||
        !has_enum_member(ncid, quality_var, "good", 1)) {
        fail("FCI CLM enum class values do not match the validated product contract");
    }

    int cloud_ndims = 0, cloud_dimids[NC_MAX_VAR_DIMS] = {0};
    int quality_ndims = 0, quality_dimids[NC_MAX_VAR_DIMS] = {0};
    int x_ndims = 0, x_dimids[NC_MAX_VAR_DIMS] = {0};
    int y_ndims = 0, y_dimids[NC_MAX_VAR_DIMS] = {0};
    nc_check(nc_inq_var(ncid, cloud_var, NULL, NULL, &cloud_ndims, cloud_dimids, NULL), "inspect cloud_state dimensions");
    nc_check(nc_inq_var(ncid, quality_var, NULL, NULL, &quality_ndims, quality_dimids, NULL), "inspect quality dimensions");
    nc_check(nc_inq_var(ncid, x_var, NULL, NULL, &x_ndims, x_dimids, NULL), "inspect x dimensions");
    nc_check(nc_inq_var(ncid, y_var, NULL, NULL, &y_ndims, y_dimids, NULL), "inspect y dimensions");
    if (cloud_ndims != 2 || quality_ndims != 2 || x_ndims != 1 || y_ndims != 1 ||
        cloud_dimids[0] != quality_dimids[0] || cloud_dimids[1] != quality_dimids[1] ||
        cloud_dimids[1] != x_dimids[0] || cloud_dimids[0] != y_dimids[0]) {
        fail("cloud_state, quality and x/y dimensions are inconsistent");
    }

    size_t rows = 0, columns = 0, x_length = 0, y_length = 0;
    nc_check(nc_inq_dimlen(ncid, cloud_dimids[0], &rows), "read row dimension");
    nc_check(nc_inq_dimlen(ncid, cloud_dimids[1], &columns), "read column dimension");
    nc_check(nc_inq_dimlen(ncid, x_dimids[0], &x_length), "read x length");
    nc_check(nc_inq_dimlen(ncid, y_dimids[0], &y_length), "read y length");
    if (rows == 0 || columns == 0 || rows > MAX_GRID || columns > MAX_GRID ||
        x_length != columns || y_length != rows || rows > SIZE_MAX / columns) {
        fail("invalid FCI CLM full-disk grid dimensions");
    }

    double x_scale = get_double_attribute(ncid, x_var, "scale_factor");
    double x_offset = get_double_attribute(ncid, x_var, "add_offset");
    double y_scale = get_double_attribute(ncid, y_var, "scale_factor");
    double y_offset = get_double_attribute(ncid, y_var, "add_offset");
    double height = get_double_attribute(ncid, projection_var, "perspective_point_height");
    double semi_major = get_double_attribute(ncid, projection_var, "semi_major_axis");
    double semi_minor = get_double_attribute(ncid, projection_var, "semi_minor_axis");
    double longitude_origin = get_double_attribute(ncid, projection_var, "longitude_of_projection_origin");
    char sweep_axis[32] = {0};
    size_t sweep_length = 0;
    nc_check(nc_inq_attlen(ncid, projection_var, "sweep_angle_axis", &sweep_length), "read sweep axis length");
    if (sweep_length == 0 || sweep_length >= sizeof(sweep_axis) ||
        nc_get_att_text(ncid, projection_var, "sweep_angle_axis", sweep_axis) != NC_NOERR) {
        fail("invalid geostationary sweep-angle axis");
    }
    sweep_axis[sweep_length] = '\0';
    if (strcmp(sweep_axis, "y") != 0 || x_scale == 0.0 || y_scale == 0.0 || height <= 0.0) {
        fail("unsupported FCI geostationary projection parameters");
    }

    size_t total = rows * columns;
    unsigned char *cloud = (unsigned char *)malloc(total);
    unsigned char *quality = (unsigned char *)malloc(total);
    if (!cloud || !quality) fail("out of memory reading FCI CLM grids");
    nc_check(nc_get_var(ncid, cloud_var, cloud), "read cloud_state enum grid");
    nc_check(nc_get_var(ncid, quality_var, quality), "read overall quality enum grid");
    nc_check(nc_close(ncid), "close NetCDF product");
    ncid = -1;

    char proj_definition[512];
    int proj_length = snprintf(proj_definition, sizeof(proj_definition),
        "+proj=geos +h=%.3f +lon_0=%.12f +sweep=%s +a=%.3f +b=%.3f +units=m +no_defs +type=crs",
        height, longitude_origin, sweep_axis, semi_major, semi_minor);
    if (proj_length < 0 || (size_t)proj_length >= sizeof(proj_definition)) fail("projection definition is too long");
    PJ_CONTEXT *context = proj_context_create();
    if (!context) fail("cannot create PROJ context");
    PJ *transform = proj_create_crs_to_crs(context, "EPSG:3857", proj_definition, NULL);
    if (!transform) fail("cannot construct EPSG:3857 to MTG geostationary transform");
    PJ *normalised = proj_normalize_for_visualization(context, transform);
    if (!normalised) fail("cannot normalise geostationary coordinate transform");
    proj_destroy(transform);
    transform = normalised;

    const double tile_world = 2.0 * WEB_MERCATOR_HALF_WORLD;
    unsigned char *mask = (unsigned char *)malloc((size_t)TILE_SIZE * TILE_SIZE);
    if (!mask) fail("out of memory allocating cloud mask tile");

    for (size_t tile_index = 0; tile_index < tile_count; tile_index++) {
        int z = tiles[tile_index * 3], tile_x = tiles[tile_index * 3 + 1], tile_y = tiles[tile_index * 3 + 2];
        double tile_span = tile_world / (double)(1 << z);
        double west = -WEB_MERCATOR_HALF_WORLD + (double)tile_x * tile_span;
        double north = WEB_MERCATOR_HALF_WORLD - (double)tile_y * tile_span;
        for (int py = 0; py < TILE_SIZE; py++) {
            for (int px = 0; px < TILE_SIZE; px++) {
                // The 5568x5568 FCI classification grid is substantially finer
                // than a 1024px Web-Mercator output tile at zoom 2. A single
                // nearest-neighbour lookup aliases that grid and creates
                // speckled transparent holes along cloud boundaries. Sample a
                // 3x3 regular grid across each output pixel and use the
                // majority processed classification instead. This preserves
                // the published tile dimensions and source imagery resolution.
                unsigned int clear_votes = 0;
                unsigned int cloud_votes = 0;
                for (int sample_y = 0; sample_y < 3; sample_y++) {
                    double mercator_y = north -
                        ((double)py + ((double)sample_y + 0.5) / 3.0) * tile_span / TILE_SIZE;
                    for (int sample_x = 0; sample_x < 3; sample_x++) {
                        double mercator_x = west +
                            ((double)px + ((double)sample_x + 0.5) / 3.0) * tile_span / TILE_SIZE;
                        proj_errno_reset(transform);
                        PJ_COORD projected = proj_trans(transform, PJ_FWD,
                            proj_coord(mercator_x, mercator_y, 0.0, 0.0));
                        if (proj_errno(transform) != 0 ||
                            !isfinite(projected.xy.x) || !isfinite(projected.xy.y)) {
                            continue;
                        }
                        double scan_x = projected.xy.x / height;
                        double scan_y = projected.xy.y / height;
                        double raw_x = (scan_x - x_offset) / x_scale;
                        double raw_y = (scan_y - y_offset) / y_scale;
                        long column = lround(raw_x) - 1;
                        long row = lround(raw_y) - 1;
                        if (row < 0 || column < 0 ||
                            (size_t)row >= rows || (size_t)column >= columns) {
                            continue;
                        }
                        size_t source_index = (size_t)row * columns + (size_t)column;
                        unsigned int state = cloud[source_index];
                        unsigned int quality_state = quality[source_index];
                        // Quality 2 (restoral) and 3 (sunlight) are processed
                        // classifications. Only quality 0 is unprocessed.
                        if (quality_state == 0) continue;
                        if (state == 1) clear_votes++;
                        else if (state == 2 || state == 3) cloud_votes++;
                    }
                }
                size_t output_index = (size_t)py * TILE_SIZE + (size_t)px;
                if (clear_votes == 0 && cloud_votes == 0) {
                    mask[output_index] = 0;
                } else {
                    // Resolve ties toward cloud so narrow cloud bands are not
                    // erased by an equal number of clear/contaminated samples.
                    mask[output_index] = cloud_votes >= clear_votes ? 2 : 1;
                }
            }
        }
        char tile_directory[PATH_MAX], output_path[PATH_MAX];
        int n = snprintf(tile_directory, sizeof(tile_directory), "%s/%d/%d", output_root, z, tile_x);
        if (n < 0 || (size_t)n >= sizeof(tile_directory) || !ensure_directory(tile_directory)) {
            fail("cannot create cloud mask tile directory");
        }
        n = snprintf(output_path, sizeof(output_path), "%s/%d.bin", tile_directory, tile_y);
        if (n < 0 || (size_t)n >= sizeof(output_path)) fail("cloud mask output path is too long");
        FILE *output = fopen(output_path, "wb");
        if (!output) fail("cannot create cloud mask tile output");
        size_t bytes = (size_t)TILE_SIZE * TILE_SIZE;
        size_t written = fwrite(mask, 1, bytes, output);
        int close_status = fclose(output);
        if (written != bytes || close_status != 0) fail("could not write complete cloud mask tile");
    }

    free(mask);
    free(cloud);
    free(quality);
    free(tiles);
    proj_destroy(transform);
    proj_context_destroy(context);
    printf("FCI CLM native tile decode complete: %zu tile(s), %zux%zu source grid, processed quality states 1-3.\n",
           tile_count, columns, rows);
    return 0;
}
